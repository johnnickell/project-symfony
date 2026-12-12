<?php

declare(strict_types=1);

namespace App\Adapter\Http\Security\Account;

use App\Adapter\Http\Input\Account\AccountAuthOperation;
use App\Adapter\Persistence\Account\DbalAccountAuthAttempts;
use Fight\AccessControl\Application\AccessControl\User\Service\LoginThrottle;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Error\Exception\RateLimitExceeded;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * Class AccountAuthAttempts
 *
 * Applies the independently committed browser and canonical-email budgets
 */
final readonly class AccountAuthAttempts implements LoginThrottle
{
    /**
     * Constructs AccountAuthAttempts
     */
    public function __construct(private DbalAccountAuthAttempts $attempts, #[SensitiveParameter] private string $key)
    {
        if (preg_match('/\A[0-9a-f]{64}\z/', $key) !== 1) {
            throw new InvalidArgumentException('Account admission requires a private hexadecimal key.');
        }
    }

    /**
     * @inheritDoc
     */
    public function allows(#[SensitiveParameter] EmailAddress $email): bool
    {
        try {
            $this->attempts->consume([$this->digest('email:'.$email->canonical()) => 5]);
        } catch (RateLimitExceeded) {
            return false;
        }

        return true;
    }

    /**
     * Checks the trusted peer and the selected endpoint before package work
     */
    public function checkEndpoint(
        AccountAuthOperation $operation,
        string $peer,
        #[SensitiveParameter] ?EmailAddress $resetEmail = null
    ): void {
        $address = inet_pton($peer);
        if ($address === false) {
            throw new RateLimitExceeded(retryDelaySeconds: 60);
        }

        $peerLimit = $operation === AccountAuthOperation::ACTIVATE ? 10 : 20;
        $budgets = [
            $this->digest('endpoint:'.$operation->value)             => 300,
            $this->digest('network:'.$operation->value.':'.$address) => $peerLimit
        ];
        if ($resetEmail !== null) {
            $budgets[$this->digest('reset-email:'.$resetEmail->canonical())] = 3;
        }

        $this->attempts->consume($budgets);
    }

    /**
     * Bounds new issuance per live actor independently of recovery and status
     */
    public function checkInvitationIssue(UserId $actor): void
    {
        $this->attempts->consume([$this->digest('invitation:issue:'.$actor->toString()) => 10], 60);
    }

    /**
     * Bounds status lookups per live actor without charging by the queried identity
     */
    public function checkInvitationStatus(UserId $actor): void
    {
        $this->attempts->consume([$this->digest('invitation:status:'.$actor->toString()) => 60], 60);
    }

    /**
     * Checks the recovery budget for both actor and actor/target together
     *
     * @phpstan-param 'retry'|'resend'|'email' $operation
     */
    public function checkInvitationRecovery(UserId $actor, UserId $target, string $operation): void
    {
        $scope = 'invitation:'.$operation.':'.$actor->toString();
        $limit = $operation === 'retry' ? 5 : 3;
        $this->attempts->consume([
            $this->digest($scope)                         => $limit,
            $this->digest($scope.':'.$target->toString()) => $limit
        ], 60);
    }

    /**
     * Returns a keyed digest of the bucket identity
     */
    private function digest(#[SensitiveParameter] string $identity): string
    {
        return hash_hmac('sha256', $identity, $this->key);
    }
}

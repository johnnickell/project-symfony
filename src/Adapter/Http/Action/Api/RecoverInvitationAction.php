<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api;

use App\Adapter\Http\Account\AccountAdministrationCommit;
use App\Adapter\Http\Input\Account\AccountAuthInput;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\SessionResponder;
use App\Adapter\Http\Security\Account\AccountAuthAttempts;
use App\Adapter\Http\Security\Account\CookieMutationAdmission;
use App\Adapter\Http\Security\Account\ProtectedAccountAccess;
use App\Adapter\Persistence\Account\DbalFirstAdminProgress;
use Fight\AccessControl\Application\AccessControl\Authorization\Attribute\RequiresPermission;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\ResendInvitationDelivery;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\RetryInvitationDelivery;
use Fight\AccessControl\Domain\AccessControl\User\Command\CorrectPendingInvitation;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Error\Exception\PermissionDenied;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\Error\Exception\ServiceUnavailable;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Event\EventDispatchFailed;
use Fight\Common\Domain\Exception\DomainException;
use Fight\Common\Domain\Messaging\Command\Command;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use ProjectTooling\OpenApi\OpenApiOperation;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * Class RecoverInvitationAction
 *
 * Changes existing invitation work without issuing a new account or sending mail
 */
final readonly class RecoverInvitationAction
{
    private const string PERMISSION = 'MANAGE_USER_INVITATIONS';

    /**
     * Constructs RecoverInvitationAction
     */
    public function __construct(
        private CookieMutationAdmission $transport,
        private AccountAuthInput $input,
        private ProtectedAccountAccess $access,
        private AccountAuthAttempts $attempts,
        private UserRepository $users,
        private DbalFirstAdminProgress $bootstrap,
        private AccountAdministrationCommit $commit,
        private SessionResponder $responder
    ) {
    }

    /**
     * Reconciles only a known invitation target outside the pending bootstrap reservation
     *
     * @phpstan-param 'retry'|'resend'|'email' $operation
     */
    #[OpenApiOperation(
        'account_invitation_retry',
        'Retry eligible persisted delivery (MANAGE_USER_INVITATIONS).',
        SessionResponder::class,
        AccountWire::BEARER
    )]
    #[OpenApiOperation(
        'account_invitation_resend',
        'Queue a replacement delivery generation (MANAGE_USER_INVITATIONS).',
        SessionResponder::class,
        AccountWire::BEARER
    )]
    #[OpenApiOperation(
        'account_invitation_email',
        'Correct a pending invitation address (MANAGE_USER_INVITATIONS).',
        SessionResponder::class,
        AccountWire::BEARER,
        body: ['email' => AccountWire::EMAIL]
    )]
    #[RequiresPermission(self::PERMISSION)]
    #[IsGranted('PERMISSION_TO:'.self::PERMISSION)]
    #[Route(
        '/api/v1/invitations/{userId}/retry',
        name: 'account_invitation_retry',
        defaults: ['operation' => 'retry'],
        methods: ['POST']
    )]
    #[Route(
        '/api/v1/invitations/{userId}/resend',
        name: 'account_invitation_resend',
        defaults: ['operation' => 'resend'],
        methods: ['POST']
    )]
    #[Route(
        '/api/v1/invitations/{userId}/email',
        name: 'account_invitation_email',
        defaults: ['operation' => 'email'],
        methods: ['PATCH']
    )]
    public function handle(
        #[SensitiveParameter] Request $request,
        string $userId,
        string $operation
    ): JsonResponse {
        try {
            $principal = $this->access->requirePermission(self::PERMISSION);
            $actor = $principal->getUserId();
            $target = UserId::fromString(ProtectedAccountAccess::canonicalId($userId));
            $command = $this->command($request, $actor, $target, $operation);
            if ($this->users->getById($target) === null || $this->bootstrap->isPending($target)) {
                throw new PermissionDenied();
            }

            $this->attempts->checkInvitationRecovery($actor, $target, $operation);
            try {
                $this->commit->execute($principal, self::PERMISSION, $command, function () use ($target): void {
                    if (!$this->commit->lockUser($target) || $this->bootstrap->isPending($target)) {
                        throw new PermissionDenied();
                    }
                });
            } catch (EventDispatchFailed) {
                throw new ServiceUnavailable();
            } catch (ResourceNotFound) {
                throw new StateConflict();
            }

            return $this->responder->respond(null);
        } catch (Throwable $throwable) {
            return $this->responder->respond($throwable);
        }
    }

    /**
     * Maps the route-owned recovery intent to one released command
     *
     * @phpstan-param 'retry'|'resend'|'email' $operation
     */
    private function command(
        #[SensitiveParameter] Request $request,
        UserId $actor,
        UserId $target,
        string $operation
    ): Command {
        if ($operation === 'email') {
            $input = get_object_vars($this->input->protectedMutation($request, 'PATCH'));
            $raw = $input['email'] ?? null;
            if (count($input) !== 1 || !is_string($raw) || strlen($raw) > AccountAuthInput::LIMITS['email']) {
                throw new InvalidInput();
            }

            try {
                $email = EmailAddress::fromString(EmailAddress::fromString($raw)->canonical());
            } catch (DomainException) {
                throw new InvalidInput();
            }

            return new CorrectPendingInvitation($actor, $target, $email);
        }

        $this->transport->assertEmptyPost($request);

        return match ($operation) {
            'retry'  => new RetryInvitationDelivery($actor, $target),
            'resend' => new ResendInvitationDelivery($actor, $target)
        };
    }
}

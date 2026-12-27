<?php

declare(strict_types=1);

namespace App\Adapter\Mail\Account;

use Closure;
use Fight\AccessControl\Application\AccessControl\CredentialDelivery\Service\CredentialDeliveryInvocation;
use Fight\AccessControl\Application\AccessControl\CredentialDelivery\Service\CredentialDeliveryOutcome;
use Fight\AccessControl\Application\AccessControl\CredentialDelivery\Service\CredentialDeliveryProvider;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDeliveryId;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrantRepository;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationOrigin;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetDeliveryId;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrantRepository;
use InvalidArgumentException;
use SensitiveParameter;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * Class SmtpCredentialDelivery
 *
 * Delivers a package-owned credential attempt over the configured SMTP transport.
 */
final readonly class SmtpCredentialDelivery implements CredentialDeliveryProvider
{
    /**
     * Constructs SmtpCredentialDelivery
     *
     * @phpstan-param Closure(): TransportInterface $transport
     */
    public function __construct(
        private Closure $transport,
        private ActivationGrantRepository $activationGrants,
        private PasswordResetGrantRepository $resetGrants,
        private string $origin,
        private string $sender
    ) {
        $label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';
        $host = "~\Ahttps://(?:$label\.)*$label(?::([1-9][0-9]{0,4}))?\z~";
        if (
            strlen($origin) > 261 || preg_match($host, $origin, $parts) !== 1
            || (isset($parts[1]) && (strlen($origin) > 253 || (int) $parts[1] > 65535 || $parts[1] === '443'))
        ) {
            throw new InvalidArgumentException('Credential mail requires an exact configured HTTPS origin.');
        }
    }

    /**
     * @inheritDoc
     */
    public function deliver(#[SensitiveParameter] CredentialDeliveryInvocation $invocation): CredentialDeliveryOutcome
    {
        $purpose = $invocation->getPurpose();
        if (
            $purpose === 'email_change' || ($purpose === 'activation'
                && $invocation->getActivationOrigin() !== ActivationOrigin::PRIVATE_INVITATION)
        ) {
            return CredentialDeliveryOutcome::PERMANENT_FAILURE;
        }

        try {
            // Only immutable User routing data is read here; claim authority belongs to the package handler.
            $id = $invocation->getIdempotencyId();
            if ($purpose === 'activation') {
                $grant = $this->activationGrants->getByDeliveryId(ActivationDeliveryId::fromString($id));
                $path = '/activate';
                $subject = 'Your Fight Symfony invitation';
            } else {
                $grant = $this->resetGrants->getByDeliveryId(PasswordResetDeliveryId::fromString($id));
                $path = '/reset-password/complete';
                $subject = 'Reset your Fight Symfony password';
            }

            if ($grant === null) {
                return CredentialDeliveryOutcome::RETRYABLE_FAILURE;
            }

            $link = $this->origin.$path.'#'.http_build_query([
                'user_id'    => $grant->getUserId()->toString(),
                'credential' => $invocation->getCredential()
            ], '', '&', PHP_QUERY_RFC3986);
            $message = new Email()
                ->from($this->sender)
                ->to($invocation->getEmail()->canonical())
                ->subject($subject)
                ->text($link."\n");
            $headers = $message->getHeaders();
            $headers->addIdHeader('Message-ID', $purpose.'.'.$id.'@symfony.invalid');
            $headers->addTextHeader('Auto-Submitted', 'auto-generated');

            // Discard the transport and its per-message SMTP diagnostics after each attempt.
            $sent = ($this->transport)()->send($message) !== null;

            return $sent ? CredentialDeliveryOutcome::DELIVERED : CredentialDeliveryOutcome::RETRYABLE_FAILURE;
        } catch (Throwable) {
            // Do not expose lookup or message diagnostics to callers.
            return CredentialDeliveryOutcome::RETRYABLE_FAILURE;
        }
    }
}

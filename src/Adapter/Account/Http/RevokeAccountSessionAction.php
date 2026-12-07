<?php

declare(strict_types=1);

namespace App\Adapter\Account\Http;

use Fight\AccessControl\Domain\AccessControl\RefreshSession\Command\RevokeSession;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Exception\SessionRevocationReasonException;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionRepository;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\SessionRevocationReason;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Error\Exception\PermissionDenied;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\Error\Exception\StateConflict;
use SensitiveParameter;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * Class RevokeAccountSessionAction
 *
 * Admits one explicit session without taking audit or revocation ownership from the package
 */
final readonly class RevokeAccountSessionAction
{
    /**
     * Constructs RevokeAccountSessionAction
     */
    public function __construct(
        private AccountAuthInput $input,
        private ProtectedAccountAccess $access,
        private RefreshSessionRepository $sessions,
        private AccountAdministrationCommit $commit,
        private SessionResponder $responder
    ) {
    }

    /**
     * Dispatches revocation only for the admitted owner and leaves the current session alone
     */
    #[IsGranted(
        new Expression(
            'is_granted(subject === null ? "PERMISSION_TO:DELETE_OWN_SESSIONS" : "PERMISSION_TO:DELETE_SESSIONS")'
        ),
        subject: 'userId'
    )]
    public function handle(
        #[SensitiveParameter] Request $request,
        string $sessionId,
        ?string $userId = null
    ): JsonResponse {
        try {
            $permission = $userId === null ? 'DELETE_OWN_SESSIONS' : 'DELETE_SESSIONS';
            $principal = $this->access->requirePermission($permission);
            $actor = $principal->getUserId();
            $current = $principal->getRefreshSessionId();
            $id = RefreshSessionId::fromString(ProtectedAccountAccess::canonicalId($sessionId));
            $input = get_object_vars($this->input->protectedMutation($request, 'DELETE'));
            $reason = null;
            $owner = $actor;
            if ($userId === null) {
                if ($input !== []) {
                    throw new InvalidInput();
                }

                if ($current->equals($id)) {
                    return $this->responder->respond(new CurrentSessionConflict());
                }
            } else {
                $owner = UserId::fromString(ProtectedAccountAccess::canonicalId($userId));
                if ($actor->equals($owner)) {
                    throw new PermissionDenied();
                }

                $reason = $this->reason($input);
            }

            $session = $this->sessions->getById($id);
            if ($session === null || !$session->getId()->equals($id) || !$session->getUserId()->equals($owner)) {
                throw new StateConflict();
            }

            try {
                $this->commit->execute($principal, $permission, new RevokeSession($actor, $current, $id, $reason));
            } catch (ResourceNotFound | PermissionDenied) {
                throw new StateConflict();
            }

            return $this->responder->respond(null);
        } catch (Throwable $throwable) {
            return $this->responder->respond($throwable);
        }
    }

    /**
     * Validates one bounded explanation, not URLs or likely secrets
     *
     * @param array<string, mixed> $input
     */
    private function reason(#[SensitiveParameter] array $input): SessionRevocationReason
    {
        $raw = $input['reason'] ?? null;
        if (count($input) !== 1 || !is_string($raw) || mb_strlen($raw, 'UTF-8') > 500) {
            throw new InvalidInput();
        }

        try {
            $reason = SessionRevocationReason::fromString($raw);
        } catch (SessionRevocationReasonException) {
            throw new InvalidInput();
        }

        $private = '~[\x00-\x1f\x7f]|password|token|credential|secret|authorization|bearer|ciphertext|https?://~i';
        if (preg_match($private, $reason->toString()) !== 0) {
            throw new InvalidInput();
        }

        return $reason;
    }
}

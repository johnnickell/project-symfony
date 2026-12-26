<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Users\Sessions;

use App\Adapter\Http\Account\SessionAdministration;
use App\Adapter\Http\Input\Account\AccountAuthInput;
use App\Adapter\Http\Input\Account\JsonBody;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\V1\Sessions\RevokeSessionResponder;
use App\Adapter\Http\Security\Account\ProtectedAccountAccess;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Command\RevokeSession;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Exception\SessionAdministrationAuthorizationException;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Exception\SessionRevocationReasonException;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionRepository;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\SessionRevocationReason;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Error\Exception\PermissionDenied;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Command\CommandBus;
use ProjectTooling\OpenApi\OpenApiOperation;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * Class RevokeUserSessionAction
 *
 * Admits one explicit session without taking audit or revocation ownership from the package
 */
final readonly class RevokeUserSessionAction
{
    private const string PERMISSION = 'DELETE_SESSIONS';

    /**
     * Constructs RevokeUserSessionAction
     */
    public function __construct(
        private AccountAuthInput $input,
        private ProtectedAccountAccess $access,
        private SessionAdministration $administration,
        private RefreshSessionRepository $sessions,
        private CommandBus $commands,
        private RevokeSessionResponder $responder
    ) {
    }

    /**
     * Dispatches revocation only for the admitted owner and leaves the current session alone
     */
    #[OpenApiOperation(
        'account_revoke_other_session',
        'Revoke an eligible other user session (%permissions%) and audit the explanation privately.',
        RevokeSessionResponder::class,
        AccountWire::BEARER,
        body: ['reason' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 500]]
    )]
    #[JsonBody]
    #[Validation(rules: [['field' => 'reason', 'label' => 'Reason', 'rules' => 'required']])]
    #[IsGranted('PERMISSION_TO:'.self::PERMISSION)]
    #[Route(
        '/api/v1/users/{userId}/sessions/{sessionId}',
        name: 'account_revoke_other_session',
        methods: ['DELETE']
    )]
    public function handle(
        #[SensitiveParameter] Request $request,
        string $sessionId,
        string $userId
    ): JsonResponse {
        try {
            $principal = $this->access->requirePermission(self::PERMISSION);
            $actor = $principal->getUserId();
            $current = $principal->getRefreshSessionId();
            $id = RefreshSessionId::fromString(ProtectedAccountAccess::canonicalId($sessionId));
            $body = $this->input->protectedMutation($request, 'DELETE');
            $owner = UserId::fromString(ProtectedAccountAccess::canonicalId($userId));
            if ($actor->equals($owner)) {
                throw new PermissionDenied();
            }

            $reason = $this->reason($this->input->validateJsonBody($body, __METHOD__));

            $session = $this->sessions->getById($id);
            if ($session === null || !$session->getId()->equals($id) || !$session->getUserId()->equals($owner)) {
                throw new StateConflict();
            }

            try {
                $this->administration->admit($principal, $owner, self::PERMISSION);
                $this->commands->execute(new RevokeSession($actor, $current, $id, $reason));
            } catch (ResourceNotFound | PermissionDenied | SessionAdministrationAuthorizationException) {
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

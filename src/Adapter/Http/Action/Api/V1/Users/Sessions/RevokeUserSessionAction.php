<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Users\Sessions;

use App\Adapter\Http\Account\SessionAdministration;
use App\Adapter\Http\Input\RouteId;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\V1\Sessions\RevokeSessionResponder;
use App\Adapter\Security\Access\AccountIdentity;
use App\Adapter\Security\Access\CookieMutationAdmission;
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
use Fight\Common\Application\HttpFoundation\HttpMethod;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Application\Validation\Data\JsonObjectDecoder;
use Fight\Common\Application\Validation\ValidationService;
use ProjectTooling\OpenApi\OpenApiOperation;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * Class RevokeUserSessionAction
 *
 * Admits one explicit session without taking audit or revocation ownership from the package
 */
final readonly class RevokeUserSessionAction
{
    private const array RULES = [
        ['field' => 'reason', 'label' => 'Reason', 'rules' => 'required|type[string]|max_length[500]']
    ];

    /**
     * Constructs RevokeUserSessionAction
     */
    public function __construct(
        private CookieMutationAdmission $transport,
        private ValidationService $validation,
        private SessionAdministration $administration,
        private RefreshSessionRepository $sessions,
        private CommandBus $commandBus,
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
    #[Validation(rules: self::RULES)]
    #[IsGranted('PERMISSION_TO:DELETE_SESSIONS')]
    #[Route(
        '/api/v1/users/{userId}/sessions/{sessionId}',
        name: 'account_revoke_other_session',
        methods: [HttpMethod::DELETE]
    )]
    public function handle(
        #[SensitiveParameter] Request $request,
        string $sessionId,
        string $userId,
        #[CurrentUser] AccountIdentity $identity
    ): JsonResponse {
        try {
            $principal = $identity->principal;
            $actor = $principal->getUserId();
            $current = $principal->getRefreshSessionId();
            $id = RefreshSessionId::fromString(RouteId::canonical($sessionId));
            $this->transport->assertJsonMutation($request);
            $body = JsonObjectDecoder::decode($this->transport->boundedBody($request, 4096));
            $owner = UserId::fromString(RouteId::canonical($userId));
            if ($actor->equals($owner)) {
                throw new PermissionDenied();
            }

            /** @var array{reason: string} $input */
            $input = $this->validation->validateDeclared($body, new Validation(rules: self::RULES))->toArray();
            $reason = $this->reason($input['reason']);

            $session = $this->sessions->getById($id);
            if ($session === null || !$session->getId()->equals($id) || !$session->getUserId()->equals($owner)) {
                throw new StateConflict();
            }

            try {
                $this->administration->admit($principal, $owner, 'DELETE_SESSIONS');
                $this->commandBus->execute(new RevokeSession($actor, $current, $id, $reason));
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
     */
    private function reason(#[SensitiveParameter] string $raw): SessionRevocationReason
    {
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

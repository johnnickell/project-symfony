<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Invitations;

use App\Adapter\Http\Account\AccountInvitationRecovery;
use App\Adapter\Http\Input\RouteId;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\V1\Invitations\RecoverInvitationResponder;
use App\Adapter\Security\Access\AccountIdentity;
use App\Adapter\Security\Access\CookieMutationAdmission;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\ResendInvitationDelivery;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\HttpFoundation\HttpMethod;
use ProjectTooling\OpenApi\OpenApiOperation;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * Class ResendInvitationAction
 */
final readonly class ResendInvitationAction
{
    /**
     * Constructs ResendInvitationAction
     */
    public function __construct(
        private CookieMutationAdmission $transport,
        private AccountInvitationRecovery $accountInvitationRecovery,
        private RecoverInvitationResponder $responder
    ) {
    }

    /**
     * Handles the requested recovery of an existing invitation
     */
    #[OpenApiOperation(
        'account_invitation_resend',
        'Queue a replacement delivery generation (%permissions%).',
        RecoverInvitationResponder::class,
        AccountWire::BEARER
    )]
    #[IsGranted('PERMISSION_TO:MANAGE_USER_INVITATIONS')]
    #[Route(
        '/api/v1/invitations/{userId}/resend',
        name: 'account_invitation_resend',
        methods: [HttpMethod::POST]
    )]
    public function handle(
        #[SensitiveParameter] Request $request,
        string $userId,
        #[CurrentUser] AccountIdentity $identity
    ): JsonResponse {
        try {
            $principal = $identity->principal;
            $target = UserId::fromString(RouteId::canonical($userId));
            $this->transport->assertEmptyPost($request);
            $command = new ResendInvitationDelivery($principal->getUserId(), $target);
            $this->accountInvitationRecovery->execute($principal, $target, 'resend', $command);

            return $this->responder->respond(null);
        } catch (Throwable $throwable) {
            return $this->responder->respond($throwable);
        }
    }
}

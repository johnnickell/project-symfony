<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\Invitation;

use App\Adapter\Http\Account\AccountInvitationRecovery;
use App\Adapter\Http\Input\Account\AccountAuthInput;
use App\Adapter\Http\Input\Account\JsonBody;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\Invitation\CorrectInvitationEmailResponder;
use App\Adapter\Http\Security\Account\ProtectedAccountAccess;
use Fight\AccessControl\Domain\AccessControl\User\Command\CorrectPendingInvitation;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Domain\Exception\DomainException;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use ProjectTooling\OpenApi\OpenApiOperation;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * Class CorrectInvitationEmailAction
 */
final readonly class CorrectInvitationEmailAction
{
    /**
     * Constructs CorrectInvitationEmailAction
     */
    public function __construct(
        private AccountAuthInput $input,
        private ProtectedAccountAccess $access,
        private AccountInvitationRecovery $accountInvitationRecovery,
        private CorrectInvitationEmailResponder $responder
    ) {
    }

    /**
     * Handles the requested recovery of an existing invitation
     */
    #[OpenApiOperation(
        'account_invitation_email',
        'Correct a pending invitation address (%permissions%).',
        CorrectInvitationEmailResponder::class,
        AccountWire::BEARER,
        body: ['email' => AccountWire::EMAIL]
    )]
    #[JsonBody]
    #[Validation(rules: [['field' => 'email', 'label' => 'Invitation email', 'rules' => 'required']])]
    #[IsGranted('PERMISSION_TO:'.AccountInvitationRecovery::PERMISSION)]
    #[Route(
        '/api/v1/invitations/{userId}/email',
        name: 'account_invitation_email',
        methods: ['PATCH']
    )]
    public function handle(#[SensitiveParameter] Request $request, string $userId): JsonResponse
    {
        try {
            $principal = $this->access->requirePermission(AccountInvitationRecovery::PERMISSION);
            $target = UserId::fromString(ProtectedAccountAccess::canonicalId($userId));
            $input = $this->input->validatedMutation($request, 'PATCH', __METHOD__);
            $raw = $input['email'] ?? null;
            if (count($input) !== 1 || !is_string($raw) || strlen($raw) > AccountAuthInput::LIMITS['email']) {
                throw new InvalidInput();
            }

            try {
                $email = EmailAddress::fromString(EmailAddress::fromString($raw)->canonical());
            } catch (DomainException) {
                throw new InvalidInput();
            }

            $command = new CorrectPendingInvitation($principal->getUserId(), $target, $email);
            $this->accountInvitationRecovery->execute($principal, $target, 'email', $command);

            return $this->responder->respond(null);
        } catch (Throwable $throwable) {
            return $this->responder->respond($throwable);
        }
    }
}

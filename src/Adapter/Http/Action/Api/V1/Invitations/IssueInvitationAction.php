<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Invitations;

use App\Adapter\Http\Account\AccountInvitationIssuer;
use App\Adapter\Http\Input\Account\AccountAuthInput;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\V1\Invitations\IssueInvitationResponder;
use App\Adapter\Http\Security\Account\AccountAuthAttempts;
use App\Adapter\Http\Security\Account\ProtectedAccountAccess;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Error\Exception\RuleViolation;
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
 * Class IssueInvitationAction
 *
 * Handles only the two explicit invitation modes from a live human caller
 */
final readonly class IssueInvitationAction
{
    private const string PERMISSION = 'INVITE_USERS';

    /**
     * Constructs IssueInvitationAction
     */
    public function __construct(
        private ProtectedAccountAccess $access,
        private AccountAuthInput $input,
        private AccountAuthAttempts $attempts,
        private AccountInvitationIssuer $accountInvitationIssuer,
        private IssueInvitationResponder $responder
    ) {
    }

    /**
     * Issues an invitation without accepting actor, target or role identities from the caller
     */
    #[OpenApiOperation(
        'account_invitation_issue',
        'Issue once (%permissions%); super_admin also needs ASSIGN_SUPER_ADMIN and explicit confirmation.',
        IssueInvitationResponder::class,
        AccountWire::BEARER,
        body: [
            'email'               => AccountWire::EMAIL,
            'mode'                => ['type' => 'string', 'enum' => ['ordinary', 'super_admin']],
            'confirm_super_admin' => ['type' => 'boolean']
        ],
        required: ['email', 'mode']
    )]
    #[Validation(rules: [
        ['field' => 'email', 'label' => 'Invitation email', 'rules' => 'required|type[string]'],
        [
            'field' => 'mode',
            'label' => 'Invitation mode',
            'rules' => 'required|type[string]|in_list[ordinary,super_admin]'
        ],
        ['field' => 'confirm_super_admin', 'label' => 'Confirm Super Admin', 'rules' => 'type[bool]']
    ])]
    #[IsGranted('PERMISSION_TO:'.self::PERMISSION)]
    #[Route('/api/v1/invitations', name: 'account_invitation_issue', methods: ['POST'])]
    public function handle(#[SensitiveParameter] Request $request): JsonResponse
    {
        try {
            $principal = $this->access->requirePermission(self::PERMISSION);
            /** @var array{email: string, mode: string, confirm_super_admin?: bool} $input */
            $input = $this->input->validatedMutation($request, 'POST', __METHOD__);
            $email = $input['email'];
            $mode = $input['mode'];
            if (strlen($email) > AccountAuthInput::LIMITS['email']) {
                throw new InvalidInput();
            }

            $elevated = $mode === 'super_admin';
            if ($elevated) {
                $this->access->requirePermission('ASSIGN_SUPER_ADMIN');
                if (($input['confirm_super_admin'] ?? false) !== true) {
                    throw new RuleViolation();
                }
            }

            try {
                $address = EmailAddress::fromString(EmailAddress::fromString($email)->canonical());
            } catch (DomainException) {
                throw new InvalidInput();
            }

            $this->attempts->checkInvitationIssue($principal->getUserId());

            return $this->responder->respond($this->accountInvitationIssuer->issue($principal, $address, $elevated));
        } catch (Throwable $throwable) {
            return $this->responder->respond($throwable);
        }
    }
}

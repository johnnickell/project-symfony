<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Invitations;

use App\Adapter\Http\Account\AccountInvitationIssuer;
use App\Adapter\Http\Input\AccountForm;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\V1\Invitations\IssueInvitationResponder;
use App\Adapter\Security\Access\AccountAuthAttempts;
use App\Adapter\Security\Access\AccountIdentity;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Fight\Common\Application\Attribute\JsonBody;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Error\Exception\PermissionDenied;
use Fight\Common\Application\Error\Exception\RuleViolation;
use Fight\Common\Application\HttpFoundation\HttpMethod;
use Fight\Common\Domain\Exception\DomainException;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use ProjectTooling\OpenApi\OpenApiOperation;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * Class IssueInvitationAction
 *
 * Handles only the two explicit invitation modes from a live human caller
 */
final readonly class IssueInvitationAction
{
    /**
     * Constructs IssueInvitationAction
     */
    public function __construct(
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
    #[JsonBody]
    #[Validation(rules: [
        ['field' => 'email', 'label' => 'Invitation email', 'rules' => 'required|type[string]'],
        [
            'field' => 'mode',
            'label' => 'Invitation mode',
            'rules' => 'required|type[string]|in_list[ordinary,super_admin]'
        ],
        ['field' => 'confirm_super_admin', 'label' => 'Confirm Super Admin', 'rules' => 'type[bool]']
    ])]
    #[IsGranted('PERMISSION_TO:INVITE_USERS')]
    #[Route('/api/v1/invitations', name: 'account_invitation_issue', methods: [HttpMethod::POST])]
    public function handle(
        #[SensitiveParameter] Request $request,
        #[CurrentUser] AccountIdentity $identity
    ): JsonResponse {
        try {
            $principal = $identity->principal;
            /** @var array{email: string, mode: string, confirm_super_admin?: bool} $input */
            $input = $request->request->all();
            $email = $input['email'];
            $mode = $input['mode'];
            if (strlen($email) > AccountForm::RULES['max']['email']) {
                throw new InvalidInput();
            }

            $elevated = $mode === 'super_admin';
            if ($elevated) {
                if (!$principal->hasPermission(PermissionName::fromString('ASSIGN_SUPER_ADMIN'))) {
                    throw new PermissionDenied();
                }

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

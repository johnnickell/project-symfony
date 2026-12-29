<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Invitations;

use App\Adapter\Http\Account\AccountInvitationRecovery;
use App\Adapter\Http\Input\AccountForm;
use App\Adapter\Http\Input\RouteId;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\V1\Invitations\RecoverInvitationResponder;
use App\Adapter\Security\Access\AccountIdentity;
use App\Adapter\Security\Access\CookieMutationAdmission;
use Fight\AccessControl\Domain\AccessControl\User\Command\CorrectPendingInvitation;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\HttpFoundation\HttpMethod;
use Fight\Common\Application\Validation\Data\JsonObjectDecoder;
use Fight\Common\Application\Validation\ValidationService;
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
 * Class CorrectInvitationEmailAction
 */
final readonly class CorrectInvitationEmailAction
{
    private const array RULES = [
        ['field' => 'email', 'label' => 'Invitation email', 'rules' => 'required|type[string]']
    ];

    /**
     * Constructs CorrectInvitationEmailAction
     */
    public function __construct(
        private CookieMutationAdmission $transport,
        private ValidationService $validation,
        private AccountInvitationRecovery $accountInvitationRecovery,
        private RecoverInvitationResponder $responder
    ) {
    }

    /**
     * Handles the requested recovery of an existing invitation
     */
    #[OpenApiOperation(
        'account_invitation_email',
        'Correct a pending invitation address (%permissions%).',
        RecoverInvitationResponder::class,
        AccountWire::BEARER,
        body: ['email' => AccountWire::EMAIL]
    )]
    #[Validation(rules: self::RULES)]
    #[IsGranted('PERMISSION_TO:MANAGE_USER_INVITATIONS')]
    #[Route(
        '/api/v1/invitations/{userId}/email',
        name: 'account_invitation_email',
        methods: [HttpMethod::PATCH]
    )]
    public function handle(
        #[SensitiveParameter] Request $request,
        string $userId,
        #[CurrentUser] AccountIdentity $identity
    ): JsonResponse {
        try {
            $principal = $identity->principal;
            $target = UserId::fromString(RouteId::canonical($userId));
            $this->transport->assertJsonMutation($request);
            $body = JsonObjectDecoder::decode($this->transport->boundedBody($request, 4096));
            /** @var array{email: string} $input */
            $input = $this->validation->validateDeclared($body, new Validation(rules: self::RULES))->toArray();
            $raw = $input['email'];
            if (strlen($raw) > AccountForm::RULES['max']['email']) {
                throw new InvalidInput();
            }

            try {
                $email = EmailAddress::fromString(EmailAddress::fromString($raw)->canonical());
            } catch (DomainException) {
                throw new InvalidInput();
            }

            $command = new CorrectPendingInvitation($principal->getUserId(), $target, $email);
            $this->accountInvitationRecovery->execute($principal->getUserId(), $command);

            return $this->responder->respond(null);
        } catch (Throwable $throwable) {
            return $this->responder->respond($throwable);
        }
    }
}

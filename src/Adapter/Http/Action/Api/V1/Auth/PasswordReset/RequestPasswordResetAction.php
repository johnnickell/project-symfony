<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Auth\PasswordReset;

use App\Adapter\Http\Input\AccountForm;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\V1\Auth\PasswordReset\RequestPasswordResetResponder;
use Closure;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\Command\RequestPasswordReset;
use Fight\Common\Application\Attribute\JsonBody;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\HttpFoundation\HttpMethod;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use ProjectTooling\OpenApi\OpenApiOperation;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;

/**
 * Class RequestPasswordResetAction
 *
 * Requests recovery without identifying eligibility or sending mail in the request
 */
final readonly class RequestPasswordResetAction
{
    /**
     * Constructs RequestPasswordResetAction
     *
     * @phpstan-param Closure(true): (int|float) $monotonicNanoseconds
     * @phpstan-param Closure(int): void $waitMicroseconds
     */
    public function __construct(
        private CommandBus $commandBus,
        private RequestPasswordResetResponder $responder,
        private Closure $monotonicNanoseconds,
        private Closure $waitMicroseconds
    ) {
    }

    /**
     * Dispatches admitted intent and gives the same acknowledgement for every account state
     */
    #[OpenApiOperation(
        'account_password_reset',
        'Acknowledge a reset request without identifying accounts.',
        RequestPasswordResetResponder::class,
        AccountWire::NONCE,
        body: ['email' => AccountWire::EMAIL]
    )]
    #[JsonBody]
    #[Validation(formName: AccountForm::RULES['names']['request'], rules: [
        [
            'field'  => 'email',
            'label'  => 'email',
            'rules'  => 'required|type[string]|min_length[1]|max_length['.AccountForm::RULES['max']['email'].']',
            'errors' => AccountForm::RULES['messages']
        ]
    ])]
    #[Route(
        '/api/v1/auth/password-reset',
        name: 'account_password_reset',
        defaults: ['_account_no_bearer_method' => HttpMethod::POST],
        methods: [HttpMethod::POST]
    )]
    public function handle(#[SensitiveParameter] Request $request): JsonResponse
    {
        try {
            $email = EmailAddress::fromString($request->request->getString('email'));
            $started = ($this->monotonicNanoseconds)(true);
            try {
                $this->commandBus->execute(new RequestPasswordReset($email));
            } catch (StateConflict) {
                // A losing issuance race is not evidence that the address has an account.
            } finally {
                $remaining = 250_000_000 - max(0, ($this->monotonicNanoseconds)(true) - $started);
                if ($remaining > 0) {
                    ($this->waitMicroseconds)((int) ceil($remaining / 1000));
                }
            }

            return $this->responder->respond(null);
        } catch (Throwable $throwable) {
            return $this->responder->respond($throwable);
        }
    }
}

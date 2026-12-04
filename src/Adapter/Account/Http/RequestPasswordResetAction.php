<?php

declare(strict_types=1);

namespace App\Adapter\Account\Http;

use Closure;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\Command\RequestPasswordReset;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Command\CommandBus;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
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
        private AccountAuthInput $input,
        private CommandBus $commands,
        private SessionResponder $responder,
        private Closure $monotonicNanoseconds,
        private Closure $waitMicroseconds
    ) {
    }

    /**
     * Dispatches admitted intent and gives the same acknowledgement for every account state
     */
    public function handle(#[SensitiveParameter] Request $request): JsonResponse
    {
        try {
            $email = $this->input->resetRequest($request);
            $started = ($this->monotonicNanoseconds)(true);
            try {
                $this->commands->execute(new RequestPasswordReset($email));
            } catch (StateConflict) {
                // A losing issuance race is not evidence that the address has an account.
            } finally {
                $remaining = 250_000_000 - max(0, ($this->monotonicNanoseconds)(true) - $started);
                if ($remaining > 0) {
                    ($this->waitMicroseconds)((int) ceil($remaining / 1000));
                }
            }

            return $this->responder->respond(null, acknowledgement: ['accepted' => true]);
        } catch (Throwable $throwable) {
            return $this->responder->respond($throwable);
        }
    }
}

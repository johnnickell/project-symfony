<?php

declare(strict_types=1);

namespace App\Adapter\Http\Middleware;

use App\Adapter\Http\Input\Account\AccountAuthInput;
use App\Adapter\Http\Response\AccountResponse;
use Fight\Common\Application\Attribute\Validation;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Throwable;

/**
 * Class AccountValidationListener
 *
 * Supplies admitted JSON input to Actions after Symfony has evaluated IsGranted
 */
final readonly class AccountValidationListener
{
    /**
     * Constructs AccountValidationListener
     */
    public function __construct(private AccountAuthInput $input, private AccountResponse $responses)
    {
    }

    /**
     * Validates input after Symfony 8.1 controller attributes run at priority -10000
     */
    #[AsEventListener(event: KernelEvents::CONTROLLER_ARGUMENTS, priority: -10001)]
    public function admit(ControllerArgumentsEvent $event): void
    {
        $request = $event->getRequest();
        if ($request->attributes->get('_account_defer_validation') === true) {
            return;
        }

        $declaration = $event->getAttributes(Validation::class)[0] ?? null;
        if ($declaration === null) {
            return;
        }

        try {
            $this->input->prepare($request, $declaration);
        } catch (Throwable $throwable) {
            $event->setController(fn (): JsonResponse => $this->responses->failure($throwable));
            $event->setArguments([]);
        }
    }
}

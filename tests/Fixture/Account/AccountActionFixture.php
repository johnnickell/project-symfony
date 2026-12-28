<?php

declare(strict_types=1);

namespace App\Tests\Fixture\Account;

use App\Adapter\Http\Middleware\AccountRequestAdmission;
use App\Adapter\Http\Response\AccountResponse;
use App\Adapter\Security\Access\AccountAuthAttempts;
use App\Adapter\Security\Access\AccountIdentity;
use App\Adapter\Security\Access\AccountPermissionVoter;
use App\Adapter\Security\Access\CookieMutationAdmission;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\Common\Adapter\Http\Symfony\EventSubscriber\SymfonyValidationSubscriber;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\Error\Exception\PermissionDenied;
use Fight\Common\Application\Validation\ValidationService;
use LogicException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Event\ControllerAttributeEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManager;
use Symfony\Component\Security\Core\Authorization\AuthorizationChecker;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Security\Http\EventListener\IsGrantedAttributeListener;

/**
 * Runs the real JSON admission listener when exercising Actions without a booted container.
 */
final class AccountActionFixture
{
    public static function admission(
        CookieMutationAdmission $transport,
        AccountAuthAttempts $attempts,
        Clock $clock,
        AccountResponse $response
    ): AccountRequestAdmission {
        return new AccountRequestAdmission(
            $transport,
            $attempts,
            $clock,
            new SymfonyValidationSubscriber(new ValidationService()),
            $response
        );
    }

    public static function submit(
        AccountRequestAdmission $input,
        AccountResponse $response,
        callable $action,
        Request $request,
        mixed ...$arguments
    ): JsonResponse {
        return self::dispatch($input, $response, null, $action, $request, $arguments);
    }

    public static function submitForIdentity(
        ?AccountRequestAdmission $input,
        AccountResponse $response,
        ?AccountIdentity $identity,
        callable $action,
        Request $request,
        mixed ...$arguments
    ): JsonResponse {
        if ($identity === null) {
            return $response->failure(new AuthenticationRequired());
        }

        return self::dispatch($input, $response, $identity, $action, $request, $arguments);
    }

    /** @param list<mixed> $arguments */
    public static function event(callable $action, Request $request, array $arguments = []): ControllerArgumentsEvent
    {
        $event = new ControllerArgumentsEvent(
            new class () implements HttpKernelInterface {
                public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
                {
                    throw new LogicException('The fixture calls the resolved Action directly.');
                }
            },
            $action,
            $arguments,
            $request,
            HttpKernelInterface::MAIN_REQUEST
        );
        $route = $event->getAttributes(Route::class)[0] ?? null;
        if ($route !== null) {
            $request->attributes->add($route->defaults);
        }

        return $event;
    }

    /** @param list<mixed> $arguments */
    private static function dispatch(
        ?AccountRequestAdmission $input,
        AccountResponse $response,
        ?AccountIdentity $identity,
        callable $action,
        Request $request,
        array $arguments
    ): JsonResponse {
        $event = self::event($action, $request, $arguments);
        if ($identity !== null) {
            $tokens = new TokenStorage();
            $tokens->setToken(new UsernamePasswordToken($identity, 'api'));
            $checker = new AuthorizationChecker($tokens, new AccessDecisionManager([
                new AccountPermissionVoter(new NullLogger())
            ]));
            $listener = new IsGrantedAttributeListener($checker);
            try {
                foreach ($event->getAttributes(IsGranted::class) as $attribute) {
                    $listener->onKernelControllerAttribute(new ControllerAttributeEvent($attribute, $event));
                }
            } catch (AccessDeniedException) {
                return $response->failure(new PermissionDenied());
            }
        }

        $input?->admit($event);

        $result = ($event->getController())(...$event->getArguments());
        TestCase::assertInstanceOf(JsonResponse::class, $result);

        return $result;
    }
}

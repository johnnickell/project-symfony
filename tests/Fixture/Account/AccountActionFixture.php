<?php

declare(strict_types=1);

namespace App\Tests\Fixture\Account;

use App\Adapter\Http\Input\Account\AccountAuthInput;
use App\Adapter\Http\Middleware\AccountValidationListener;
use App\Adapter\Http\Response\AccountResponse;
use App\Adapter\Security\Access\AccountIdentity;
use App\Adapter\Security\Access\AccountPermissionVoter;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\Error\Exception\PermissionDenied;
use LogicException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Event\ControllerAttributeEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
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
    public static function submit(
        AccountAuthInput $input,
        AccountResponse $response,
        callable $action,
        Request $request,
        mixed ...$arguments
    ): JsonResponse {
        return self::dispatch($input, $response, null, $action, $request, $arguments);
    }

    public static function submitForIdentity(
        ?AccountAuthInput $input,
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
    private static function dispatch(
        ?AccountAuthInput $input,
        AccountResponse $response,
        ?AccountIdentity $identity,
        callable $action,
        Request $request,
        array $arguments
    ): JsonResponse {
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

        if ($input !== null) {
            new AccountValidationListener($input, $response)->admit($event);
        }

        $result = ($event->getController())(...$event->getArguments());
        TestCase::assertInstanceOf(JsonResponse::class, $result);

        return $result;
    }
}

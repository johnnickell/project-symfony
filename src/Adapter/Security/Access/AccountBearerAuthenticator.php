<?php

declare(strict_types=1);

namespace App\Adapter\Security\Access;

use App\Adapter\Http\Action\Api\V1\Auth\Password\ChangePasswordAction;
use App\Adapter\Http\Input\Account\AccountAuthInput;
use App\Adapter\Http\Response\AccountResponse;
use Closure;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\Authorization\Exception\PrincipalResolutionException;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Error\Exception\PermissionDenied;
use Fight\Common\Application\Error\Exception\RateLimitExceeded;
use Fight\Common\Application\Error\Exception\ServiceUnavailable;
use ReflectionMethod;
use RuntimeException;
use SensitiveParameter;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Throwable;

/**
 * Class AccountBearerAuthenticator
 *
 * Authenticates account requests by default in the stateless firewall
 */
final class AccountBearerAuthenticator extends AbstractAuthenticator
{
    /**
     * Constructs AccountBearerAuthenticator
     *
     * @phpstan-param Closure(): AuthenticatedUserPrincipal $principals
     */
    public function __construct(
        private readonly Closure $principals,
        private readonly CookieMutationAdmission $transport,
        private readonly AccountAuthInput $input,
        private readonly AccountResponse $responder
    ) {
    }

    /**
     * Checks whether the exact matched route and real method require bearer authentication
     */
    public function supports(Request $request): bool
    {
        return $request->attributes->get('_account_no_bearer_method') !== $request->getRealMethod();
    }

    /**
     * @inheritDoc
     */
    public function authenticate(#[SensitiveParameter] Request $request): Passport
    {
        if ($request->attributes->get('_route') === 'account_password_change') {
            $this->admitPasswordChange($request);
        }

        try {
            if (in_array($request->getRealMethod(), ['GET', 'HEAD'], true)) {
                $this->transport->assertRead($request, $request->attributes->get('_account_read_with_query') === true);
            }

            $identity = new AccountIdentity(($this->principals)());
        } catch (AuthenticationRequired | PrincipalResolutionException) {
            throw new AuthenticationException();
        } catch (InvalidInput | PermissionDenied $failure) {
            throw new AuthenticationException(previous: $failure);
        } catch (Throwable) {
            // Security may log this exception. Do not attach the internal cause or request data.
            throw new AuthenticationException(previous: new RuntimeException('Account authentication unavailable.'));
        }

        return new SelfValidatingPassport(new UserBadge(
            $identity->getUserIdentifier(),
            static fn (): AccountIdentity => $identity
        ));
    }

    /**
     * Returns control to Symfony with the admitted identity
     */
    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return null;
    }

    /**
     * Returns the safe account error without rerunning admission
     */
    public function onAuthenticationFailure(
        #[SensitiveParameter] Request $request,
        AuthenticationException $exception
    ): Response {
        return $this->responder->failure($exception->getPrevious() ?? new AuthenticationRequired());
    }

    /**
     * Returns the same account envelope for permission and target denials
     */
    #[AsEventListener(event: KernelEvents::EXCEPTION, priority: 10)]
    public function respondToDenial(ExceptionEvent $event): void
    {
        if (
            $event->getThrowable() instanceof AccessDeniedException
            && str_starts_with((string) $event->getRequest()->attributes->get('_route'), 'account_')
        ) {
            $event->setResponse($this->responder->failure(new PermissionDenied()));
        }
    }

    /**
     * Runs password-change admission before resolving live bearer authority
     */
    private function admitPasswordChange(#[SensitiveParameter] Request $request): void
    {
        try {
            $method = new ReflectionMethod(ChangePasswordAction::class, 'handle');
            $this->input->prepare($request, $method->getAttributes(Validation::class)[0]->newInstance());
        } catch (InvalidInput | PermissionDenied | RateLimitExceeded $failure) {
            throw new AuthenticationException(previous: $failure);
        } catch (ServiceUnavailable $failure) {
            // Keep the response category and retry hint, not the internal storage exception that Security could log.
            throw new AuthenticationException(previous: new ServiceUnavailable(
                retryDelaySeconds: $failure->retryDelaySeconds()
            ));
        } catch (Throwable) {
            throw new AuthenticationException(previous: new RuntimeException('Password change admission unavailable.'));
        }
    }
}

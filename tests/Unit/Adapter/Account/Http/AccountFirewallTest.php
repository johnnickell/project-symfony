<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Account\Http;

use App\Adapter\Account\Http\AccountAuthAttempts;
use App\Adapter\Account\Http\AccountAuthInput;
use App\Adapter\Account\Http\AccountBearerAuthenticator;
use App\Adapter\Account\Http\AccountCookies;
use App\Adapter\Account\Http\AccountIdentity;
use App\Adapter\Account\Http\AccountPermissionVoter;
use App\Adapter\Account\Http\CookieMutationAdmission;
use App\Adapter\Account\Http\FirewallAccountContext;
use App\Adapter\Account\Http\SessionResponder;
use App\Adapter\Account\Persistence\DbalAccountAuthAttempts;
use Closure;
use Doctrine\DBAL\Connection;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\Authorization\Exception\PrincipalResolutionException;
use Fight\AccessControl\Domain\AccessControl\Authorization\PrincipalPermission;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Adapter\Http\Error\SafeHttpErrorPolicy;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Proves account authentication handoff and exact permission voting
 */
#[CoversClass(AccountBearerAuthenticator::class)]
#[CoversClass(AccountIdentity::class)]
#[CoversClass(AccountPermissionVoter::class)]
#[CoversClass(FirewallAccountContext::class)]
#[CoversClass(CookieMutationAdmission::class)]
#[CoversClass(AccountAuthInput::class)]
#[CoversClass(AccountAuthAttempts::class)]
#[CoversClass(DbalAccountAuthAttempts::class)]
#[CoversClass(SessionResponder::class)]
final class AccountFirewallTest extends TestCase
{
    private const string ORIGIN = 'https://account.example.test';

    /**
     * Restricts the no-bearer exception to the real method of the matched route
     */
    public function testRequiresBearerUnlessTheRouteExemptsTheRealMethod(): void
    {
        $authenticator = $this->authenticator(static fn (): never => throw new PrincipalResolutionException());
        $csrf = Request::create(self::ORIGIN.'/api/v1/auth/csrf');
        self::assertTrue($authenticator->supports($csrf));
        $csrf->attributes->set('_account_no_bearer_method', 'GET');
        self::assertFalse($authenticator->supports($csrf));
        $csrf->setMethod('HEAD');
        self::assertTrue($authenticator->supports($csrf));
    }

    /**
     * Hands the verified human identity and no Symfony roles downstream
     */
    public function testUsesTheFirewallIdentityWithoutReparsingCredentials(): void
    {
        $principal = $this->principal();
        $authenticator = $this->authenticator(static fn (): AuthenticatedUserPrincipal => $principal);
        $request = Request::create(self::ORIGIN.'/api/v1/me');
        $token = $authenticator->createToken($authenticator->authenticate($request), 'api');
        self::assertSame($principal->getUserId()->toString(), $token->getUserIdentifier());
        self::assertSame([], $token->getRoleNames());
        self::assertNull($authenticator->onAuthenticationSuccess($request, $token, 'api'));

        $storage = new TokenStorage();
        $storage->setToken($token);

        $context = new FirewallAccountContext($storage);
        self::assertSame($principal, $context->principal());
        $claims = $context->getAuthenticationContext();
        self::assertSame($principal->getUserId(), $claims->getUserId());
        self::assertSame($principal->getRefreshSessionId(), $claims->getRefreshSessionId());
        self::assertSame(2, $claims->getAuthenticationVersion());

        $storage->setToken(null);
        $this->expectException(AuthenticationRequired::class);
        $context->principal();
    }

    /**
     * Denies absent authority, unrelated attributes, malformed names and non-exact grants
     */
    public function testVotesOnlyOnExactLivePermissions(): void
    {
        $principal = $this->principal();
        $auth = $this->authenticator(static fn (): AuthenticatedUserPrincipal => $principal);
        $token = $auth->createToken($auth->authenticate(Request::create(self::ORIGIN.'/api/v1/me')), 'api');
        $log = $this->createMock(LoggerInterface::class);
        $log->expects($this->once())->method('warning')
            ->with('Invalid PERMISSION_TO declaration on an account Action.');
        $voter = new AccountPermissionVoter($log);
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, null, ['ROLE_ADMIN']));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($token, null, ['PERMISSION_TO:READ_USERS']));
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($token, null, ['PERMISSION_TO:READ_USER']));
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($token, null, ['PERMISSION_TO:read_users']));
        $token->setUser($this->createStub(UserInterface::class));
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($token, null, ['PERMISSION_TO:READ_USERS']));
    }

    /**
     * Uses a uniform challenge for denied live authority and preserves prior read admission
     */
    public function testDistinguishesUnauthenticatedAndMalformedTransport(): void
    {
        $auth = $this->authenticator(static fn (): never => throw new PrincipalResolutionException('not public'));
        foreach (['' => 401, '?extra=1' => 400] as $suffix => $status) {
            $request = Request::create(self::ORIGIN.'/api/v1/me'.$suffix);
            try {
                $auth->authenticate($request);
                self::fail('Authentication should not proceed.');
            } catch (AuthenticationException $failure) {
                $response = $auth->onAuthenticationFailure($request, $failure);
                self::assertSame($status, $response->getStatusCode());
                self::assertSame($status === 401 ? 'Bearer' : null, $response->headers->get('WWW-Authenticate'));
                self::assertStringNotContainsString('not public', (string) $response->getContent());
            }
        }
    }

    /**
     * Keeps storage faults distinct from credential refusals without retaining internal details
     */
    public function testSanitizesUnexpectedAuthorityFailure(): void
    {
        $auth = $this->authenticator(static fn (): never => throw new RuntimeException('private storage failure'));
        $request = Request::create(self::ORIGIN.'/api/v1/me');
        try {
            $auth->authenticate($request);
            self::fail('Authentication should not proceed.');
        } catch (AuthenticationException $authenticationException) {
            $cause = $authenticationException->getPrevious();
            self::assertNull($cause?->getPrevious());
            self::assertSame('Account authentication unavailable.', $cause?->getMessage());
            $response = $auth->onAuthenticationFailure($request, $authenticationException);
            self::assertSame(500, $response->getStatusCode());
            self::assertStringNotContainsString('private storage failure', (string) $response->getContent());
        }
    }

    /**
     * Preserves password-change origin refusal even before a live identity is established
     */
    public function testReportsPasswordChangeAdmissionBeforeBearerChallenge(): void
    {
        $auth = $this->authenticator(static fn (): never => throw new PrincipalResolutionException());
        $request = Request::create(self::ORIGIN.'/api/v1/auth/password/change', 'POST');
        $request->attributes->set('_route', 'account_password_change');

        self::assertSame(403, $auth->onAuthenticationFailure($request, new AuthenticationException())->getStatusCode());
    }

    /**
     * Redacts Symfony permission denials without changing other routes' error handling
     */
    public function testPresentsOnlyAccountPermissionDenials(): void
    {
        $auth = $this->authenticator(static fn (): never => throw new PrincipalResolutionException());
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create(self::ORIGIN.'/api/v1/users');
        $error = new AccessDeniedException('private authorization diagnostic');
        $notAccount = new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $error);
        $auth->respondToDenial($notAccount);
        self::assertNull($notAccount->getResponse());

        $request->attributes->set('_route', 'account_list_users');
        $account = new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $error);
        $auth->respondToDenial($account);
        $response = $account->getResponse();
        self::assertNotNull($response);
        self::assertSame(403, $response->getStatusCode());
        self::assertStringNotContainsString('private authorization diagnostic', (string) $response->getContent());
    }

    /**
     * Supplies the real admission and presentation adapters with isolated collaborators
     *
     * @phpstan-param Closure(): AuthenticatedUserPrincipal $principals
     */
    private function authenticator(Closure $principals): AccountBearerAuthenticator
    {
        $clock = $this->createStub(Clock::class);
        $transport = new CookieMutationAdmission(self::ORIGIN, str_repeat('k', 32));
        $attempts = new AccountAuthAttempts(
            new DbalAccountAuthAttempts($this->createStub(Connection::class), $clock),
            str_repeat('a', 64)
        );

        return new AccountBearerAuthenticator(
            $principals,
            $transport,
            new AccountAuthInput($transport, $attempts, $clock),
            new SessionResponder(new AccountCookies(), $clock, new SafeHttpErrorPolicy(true))
        );
    }

    /**
     * Supplies one live permission without Symfony roles
     */
    private function principal(): AuthenticatedUserPrincipal
    {
        return new AuthenticatedUserPrincipal(UserId::generate(), RefreshSessionId::generate(), 2, [], [
            new PrincipalPermission(PermissionId::generate(), PermissionName::fromString('READ_USERS'))
        ]);
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Http\Account;

use App\Adapter\Http\Action\Api\V1\Auth\Password\ChangePasswordAction;
use App\Adapter\Http\Middleware\AccountRequestAdmission;
use App\Adapter\Http\Response\AccountResponse;
use App\Adapter\Persistence\Access\DbalAccountAuthAttempts;
use App\Adapter\Security\Access\AccountAuthAttempts;
use App\Adapter\Security\Access\AccountBearerAuthenticator;
use App\Adapter\Security\Access\AccountCookies;
use App\Adapter\Security\Access\AccountIdentity;
use App\Adapter\Security\Access\AccountPermissionVoter;
use App\Adapter\Security\Access\CookieMutationAdmission;
use App\Tests\Fixture\Account\AccountActionFixture;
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
use Fight\Common\Adapter\Http\Error\SafeHttpDiagnostics;
use Fight\Common\Adapter\Http\Error\SafeHttpErrorPolicy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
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
#[CoversClass(AccountRequestAdmission::class)]
#[CoversClass(CookieMutationAdmission::class)]
#[CoversClass(AccountAuthAttempts::class)]
#[CoversClass(DbalAccountAuthAttempts::class)]
#[CoversClass(AccountResponse::class)]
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

        $identity = $token->getUser();
        self::assertInstanceOf(AccountIdentity::class, $identity);
        self::assertSame($principal, $identity->principal);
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
     * Rejects password-change admission before asking the principal provider for authority
     */
    #[DataProvider('passwordChangeDenials')]
    public function testRejectsPasswordChangeBeforeResolvingPrincipal(?string $origin, string $peer, int $status): void
    {
        $auth = $this->authenticator(static fn (): never => throw new PrincipalResolutionException());
        $request = Request::create(self::ORIGIN.'/api/v1/auth/password/change', 'POST', server: [
            'CONTENT_TYPE' => 'application/json',
            'REMOTE_ADDR'  => $peer
        ], content: '{}');
        if ($origin !== null) {
            $request->headers->set('Origin', $origin);
        }

        $request->attributes->set('_route', 'account_password_change');

        self::assertFalse($auth->supports($request));
        $db = $this->createStub(Connection::class);
        $db->method('transactional')->willReturnCallback(static fn (callable $work): mixed => $work($db));
        $db->method('fetchOne')->willReturn('[]');
        $response = $this->passwordChangeResponse($request, $db);
        self::assertSame($status, $response->getStatusCode());
        self::assertNull($response->headers->get('WWW-Authenticate'));
        self::assertSame($status === 429 ? '60' : null, $response->headers->get('Retry-After'));
    }

    /**
     * Supplies ordinary admission refusals at transport, budget and input boundaries
     *
     * @return iterable<string, array{?string, string, int}>
     */
    public static function passwordChangeDenials(): iterable
    {
        yield 'origin required' => [null, '127.0.0.1', 403];
        yield 'trusted peer required for rate budget' => [self::ORIGIN, '', 429];
        yield 'password fields required' => [self::ORIGIN, '127.0.0.1', 400];
    }

    /**
     * Keeps admission outages distinct from credential refusals without passing private causes to Security
     */
    #[DataProvider('admissionOutages')]
    public function testSanitizesPasswordChangeAdmissionFailure(bool $storageUnavailable, int $status): void
    {
        $db = $this->createStub(Connection::class);
        $error = new RuntimeException('private admission failure');
        $request = new class extends Request {
            public bool $bodyUnavailable = false;

            /**
             * Simulates an unexpected failure while reading the request body
             */
            public function getContent(bool $asResource = false)
            {
                if ($this->bodyUnavailable) {
                    throw new RuntimeException('private admission failure');
                }

                return parent::getContent($asResource);
            }
        };
        $request->initialize(attributes: ['_route' => 'account_password_change'], server: [
            'HTTPS'          => 'on',
            'HTTP_HOST'      => 'account.example.test',
            'HTTP_ORIGIN'    => self::ORIGIN,
            'REQUEST_METHOD' => 'POST',
            'CONTENT_TYPE'   => 'application/json',
            'REMOTE_ADDR'    => '127.0.0.1'
        ]);
        if ($storageUnavailable) {
            $db->method('executeStatement')->willThrowException($error);
        } else {
            $request->bodyUnavailable = true;
            $db->method('transactional')->willReturnCallback(static fn (callable $work): mixed => $work($db));
            $db->method('fetchOne')->willReturn('[]');
        }

        $response = $this->passwordChangeResponse($request, $db);
        self::assertSame($status, $response->getStatusCode());
        self::assertStringNotContainsString('private admission failure', (string) $response->getContent());
    }

    /**
     * Supplies storage and unexpected request-read failures
     *
     * @return iterable<string, array{bool, int}>
     */
    public static function admissionOutages(): iterable
    {
        yield 'storage unavailable' => [true, 503];
        yield 'request read failed' => [false, 500];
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
        return new AccountBearerAuthenticator(
            $principals,
            new CookieMutationAdmission(self::ORIGIN, str_repeat('k', 32)),
            $this->responder($this->createStub(Clock::class))
        );
    }

    /**
     * Exercises password change refusals without constructing password operations
     */
    private function passwordChangeResponse(Request $request, Connection $db): JsonResponse
    {
        $clock = $this->createStub(Clock::class);
        $attempts = new AccountAuthAttempts(new DbalAccountAuthAttempts($db, $clock), str_repeat('a', 64));
        $responder = $this->responder($clock);
        $admission = AccountActionFixture::admission(
            new CookieMutationAdmission(self::ORIGIN, str_repeat('k', 32)),
            $attempts,
            $clock,
            $responder
        );
        $action = new ReflectionClass(ChangePasswordAction::class)->newInstanceWithoutConstructor();

        return AccountActionFixture::submit($admission, $responder, $action->handle(...), $request, $request);
    }

    /**
     * Supplies the safe failure presenter
     */
    private function responder(Clock $clock): AccountResponse
    {
        return new AccountResponse(
            new AccountCookies(),
            $clock,
            new SafeHttpErrorPolicy(true),
            $this->createStub(SafeHttpDiagnostics::class)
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

<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Http\Account;

use App\Adapter\Account\RandomRefreshCredentialGenerator;
use App\Adapter\Http\Action\Api\V1\Auth\ActivateInvitationAction;
use App\Adapter\Http\Action\Api\V1\Auth\LoginAction;
use App\Adapter\Http\Action\Api\V1\Auth\LogoutAction;
use App\Adapter\Http\Action\Api\V1\Auth\Password\ChangePasswordAction;
use App\Adapter\Http\Action\Api\V1\Auth\PasswordReset\CompletePasswordResetAction;
use App\Adapter\Http\Action\Api\V1\Auth\PasswordReset\RequestPasswordResetAction;
use App\Adapter\Http\Action\Api\V1\Auth\RefreshAction;
use App\Adapter\Http\Input\Account\NewPasswordPolicy;
use App\Adapter\Http\Input\Account\NewPasswordRejected;
use App\Adapter\Http\Input\PasswordReplacementForm;
use App\Adapter\Http\Middleware\AccountRequestAdmission;
use App\Adapter\Http\Responder\Api\V1\Auth\ActivateInvitationResponder;
use App\Adapter\Http\Responder\Api\V1\Auth\LoginResponder;
use App\Adapter\Http\Responder\Api\V1\Auth\LogoutResponder;
use App\Adapter\Http\Responder\Api\V1\Auth\Password\ChangePasswordResponder;
use App\Adapter\Http\Responder\Api\V1\Auth\PasswordReset\CompletePasswordResetResponder;
use App\Adapter\Http\Responder\Api\V1\Auth\PasswordReset\RequestPasswordResetResponder;
use App\Adapter\Http\Responder\Api\V1\Auth\RefreshResponder;
use App\Adapter\Http\Response\AccountResponse;
use App\Adapter\Persistence\Access\DbalAccountAuthAttempts;
use App\Adapter\Security\Access\AccountAuthAttempts;
use App\Adapter\Security\Access\AccountCookies;
use App\Adapter\Security\Access\AccountIdentity;
use App\Adapter\Security\Access\CookieMutationAdmission;
use App\Tests\Fixture\Account\AccountActionFixture;
use DateInterval;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Fight\AccessControl\Application\AccessControl\RefreshSession\Service\SessionRevocationService;
use Fight\AccessControl\Application\AccessControl\RefreshSession\SessionLifecycle;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Application\AccessControl\User\Authentication\TokenIssuer;
use Fight\AccessControl\Application\AccessControl\User\Authentication\UserAuthentication;
use Fight\AccessControl\Application\AccessControl\User\PasswordManagement;
use Fight\AccessControl\Application\AccessControl\User\Security\AuthenticationTokenPolicy;
use Fight\AccessControl\Application\AccessControl\User\Service\LoginThrottle;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationCredential;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrant;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrantRepository;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationOrigin;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\Authorization\Exception\PrincipalResolutionException;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryClaimToken;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\Command\RequestPasswordReset;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetCredential;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrant;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrantRepository;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Exception\RefreshSessionNotFoundException;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshCredential;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSession;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionRepository;
use Fight\AccessControl\Domain\AccessControl\User\PasswordHash;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\Common\Adapter\Http\Error\SafeHttpDiagnostics;
use Fight\Common\Adapter\Http\Error\SafeHttpErrorPolicy;
use Fight\Common\Application\Auth\Security\PasswordHasher;
use Fight\Common\Application\Auth\Security\PasswordValidator;
use Fight\Common\Application\Auth\Security\TokenEncoder;
use Fight\Common\Application\Error\Exception\ServiceUnavailable;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Application\Messaging\Event\EventDispatcher;
use Fight\Common\Application\Repository\TransactionalUnitOfWork;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Throwable;

/**
 * Verifies package-backed browser outcomes without changing stored account data
 */
#[CoversClass(AccountAuthAttempts::class)]
#[CoversClass(AccountRequestAdmission::class)]
#[CoversClass(AccountCookies::class)]
#[CoversClass(AccountIdentity::class)]
#[CoversClass(CookieMutationAdmission::class)]
#[CoversClass(DbalAccountAuthAttempts::class)]
#[CoversClass(LoginAction::class)]
#[CoversClass(LoginResponder::class)]
#[CoversClass(LogoutAction::class)]
#[CoversClass(LogoutResponder::class)]
#[CoversClass(RandomRefreshCredentialGenerator::class)]
#[CoversClass(RefreshAction::class)]
#[CoversClass(RefreshResponder::class)]
#[CoversClass(AccountResponse::class)]
#[CoversClass(ActivateInvitationAction::class)]
#[CoversClass(ActivateInvitationResponder::class)]
#[CoversClass(ChangePasswordAction::class)]
#[CoversClass(ChangePasswordResponder::class)]
#[CoversClass(CompletePasswordResetAction::class)]
#[CoversClass(CompletePasswordResetResponder::class)]
#[CoversClass(NewPasswordPolicy::class)]
#[CoversClass(NewPasswordRejected::class)]
#[CoversClass(RequestPasswordResetAction::class)]
#[CoversClass(RequestPasswordResetResponder::class)]
final class AccountSessionActionsTest extends TestCase
{
    private const string ORIGIN = 'https://symfony.example.test';

    private const string COOKIE = '__Secure-symfony_account_refresh';

    private const string REFRESH = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const string NONCE = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private const string ACCESS = 'synthetic.access.value';

    private const string EMAIL = 'account@example.test';

    private const int NOW = 1_800_000_000;

    /**
     * Issues only access data and rotates the host nonce after a committed login
     */
    public function testLoginPresentsCommittedSession(): void
    {
        $users = $this->createMock(UserRepository::class);
        $at = new DateTimeImmutable('@'.self::NOW);
        $user = User::invite(UserId::generate(), EmailAddress::fromString(self::EMAIL), $at);
        $hash = PasswordHash::fromString('$2y$10$G5nBtFYwPecKJZV1/bvJI.xS5MN8F/8Dz2mvZRz5VKPc2S.LxLl5.');
        $user->activate($hash, $at);
        $users->method('getByEmail')->willReturn($user);
        $users->expects($this->once())->method('replaceAuthenticationAuthorityAndAddRefreshSession')->willReturn(true);
        $validator = $this->createStub(PasswordValidator::class);
        $validator->method('validate')->willReturn(true, false);
        $throttle = $this->createStub(LoginThrottle::class);
        $throttle->method('allows')->willReturn(true);
        $clock = $this->clock();
        $auth = new UserAuthentication(
            $users,
            $this->createStub(ActivationGrantRepository::class),
            $this->unitOfWork(),
            $clock,
            $throttle,
            new RandomRefreshCredentialGenerator(),
            $this->createStub(PasswordHasher::class),
            $validator,
            $this->issuer(),
            $hash,
            $this->createStub(EventDispatcher::class)
        );
        $responder = $this->responder();
        $login = new LoginAction($auth, new LoginResponder($responder));
        $body = '{"email":"account@example.test","password":"synthetic","remember":false}';
        $request = $this->request(self::REFRESH, $body);

        $response = $this->submit($login->handle(...), $request);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['status' => 'success', 'data' => [
            'access_token' => self::ACCESS,
            'issued_at'    => self::NOW,
            'expires_at'   => self::NOW + 900
        ]], json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR));
        self::assertCount(2, $response->headers->getCookies());
        $cookies = [];
        foreach ($response->headers->getCookies() as $cookie) {
            $cookies[$cookie->getName()] = $cookie->getValue();
        }

        self::assertNotSame(self::NONCE, $cookies[AccountCookies::NONCE]);
        self::assertNotSame(self::REFRESH, $cookies[self::COOKIE]);
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));

        $wrongPassword = $this->request(null, str_replace('synthetic', 'incorrect', $body));
        $rejected = $this->submit($login->handle(...), $wrongPassword);
        self::assertSame(401, $rejected->getStatusCode());
        self::assertSame([], $rejected->headers->getCookies());

        $request->headers->set('Origin', 'https://other.example.test');
        $rejected = $this->submit($login->handle(...), $request);
        self::assertSame(403, $rejected->getStatusCode());
        self::assertSame([], $rejected->headers->getCookies());
    }

    /**
     * Redacts lifecycle storage faults and clears cookies only after admission
     */
    #[DataProvider('lifecycleFailures')]
    public function testLifecycleFailure(string $operation, ?string $cookie, ?Throwable $failure, int $status): void
    {
        $users = $this->createStub(UserRepository::class);
        $store = $this->createMock(RefreshSessionRepository::class);
        $lookup = $store->expects($cookie === null ? $this->never() : $this->once())->method('getByCredential');
        if ($failure !== null) {
            $lookup->willThrowException($failure);
        }

        $sessions = $this->lifecycle($users, $store);
        $cookies = new AccountCookies();
        $attempts = $this->attempts();
        $safeHttpDiagnostics = $this->createMock(SafeHttpDiagnostics::class);
        if ($status === 500) {
            $safeHttpDiagnostics->expects($this->once())->method('report')->with($this->identicalTo($failure));
        } else {
            $safeHttpDiagnostics->expects($this->never())->method('report');
        }

        $responder = $this->responder($safeHttpDiagnostics);
        $action = match ($operation) {
            'refresh' => new RefreshAction($attempts, $cookies, $sessions, new RefreshResponder($responder)),
            default   => new LogoutAction($attempts, $cookies, $sessions, new LogoutResponder($responder))
        };
        $request = $this->request($cookie);
        $response = AccountActionFixture::submit($this->input(), $responder, $action->handle(...), $request, $request);
        self::assertSame($status, $response->getStatusCode());
        self::assertStringNotContainsString('private fixture cause', (string) $response->getContent());
        self::assertCount(2, $response->headers->getCookies());
        foreach ($response->headers->getCookies() as $deletion) {
            self::assertTrue($deletion->isCleared());
        }

        if ($status === 401) {
            self::assertSame('Bearer', $response->headers->get('WWW-Authenticate'));
        }

        $invalid = $this->request($cookie, '{"credential":"not-admitted"}');
        $rejected = AccountActionFixture::submit($this->input(), $responder, $action->handle(...), $invalid, $invalid);
        self::assertSame(400, $rejected->getStatusCode());
        self::assertSame([], $rejected->headers->getCookies());
    }

    /**
     * Leaves browser cookies intact when refresh or logout reaches the endpoint limit
     */
    #[DataProvider('limitedEndpoints')]
    public function testEndpointLimitDoesNotClearCookies(string $operation): void
    {
        $db = $this->createStub(Connection::class);
        $db->method('transactional')->willReturnCallback(static fn (callable $work): mixed => $work($db));
        $db->method('fetchOne')->willReturn(json_encode(array_fill(0, 300, self::NOW), JSON_THROW_ON_ERROR));
        $storage = $this->createMock(RefreshSessionRepository::class);
        $storage->expects($this->never())->method('getByCredential');
        $sessions = $this->lifecycle($this->createStub(UserRepository::class), $storage);
        $responder = $this->responder();
        $attempts = $this->attempts($db);
        $cookies = new AccountCookies();
        $action = match ($operation) {
            'refresh' => new RefreshAction($attempts, $cookies, $sessions, new RefreshResponder($responder)),
            default   => new LogoutAction($attempts, $cookies, $sessions, new LogoutResponder($responder))
        };
        $request = $this->request(self::REFRESH, path: $operation);
        $response = $this->submit($action->handle(...), $request);
        self::assertSame(429, $response->getStatusCode());
        self::assertSame([], $response->headers->getCookies());
    }

    /**
     * Supplies browser endpoints with separate budgets
     *
     * @return iterable<array{string}>
     */
    public static function limitedEndpoints(): iterable
    {
        yield ['refresh'];
        yield ['logout'];
    }

    /**
     * Supplies absent, terminal and operationally unconfirmed session cases
     *
     * @return iterable<string, array{string, ?string, ?Throwable, int}>
     */
    public static function lifecycleFailures(): iterable
    {
        yield 'absent refresh' => ['refresh', null, null, 401];
        yield 'absent logout' => ['logout', null, null, 200];
        yield 'unknown logout' => ['logout', self::REFRESH, null, 200];
        yield 'missing refresh row' => [
            'refresh', self::REFRESH, new RefreshSessionNotFoundException('private fixture cause'), 401
        ];
        yield 'refresh fault' => ['refresh', self::REFRESH, new RuntimeException('private fixture cause'), 500];
        yield 'logout fault' => ['logout', self::REFRESH, new RuntimeException('private fixture cause'), 500];
    }

    /**
     * Rotates once and leaves both cookies unchanged on a bounded stale rotation conflict
     */
    public function testRefreshRotationThenConflict(): void
    {
        $at = new DateTimeImmutable('@'.self::NOW);
        $user = User::invite(UserId::generate(), EmailAddress::fromString(self::EMAIL), $at->modify('-1 day'));
        $hash = PasswordHash::fromString('$2y$10$G5nBtFYwPecKJZV1/bvJI.xS5MN8F/8Dz2mvZRz5VKPc2S.LxLl5.');
        $user->activate($hash, $at->modify('-1 day'));

        $family = RefreshSession::start(
            RefreshSessionId::generate(),
            $user->getId(),
            RefreshCredential::fromString(self::REFRESH),
            $at->modify('-1 minute'),
            $at->modify('+1 day'),
            $at->modify('+2 days'),
            $user->getAuthenticationVersion(),
            false
        );
        $next = null;
        $users = $this->createStub(UserRepository::class);
        $users->method('getById')->willReturn($user);
        $store = $this->createMock(RefreshSessionRepository::class);
        $store->method('getByCredential')->willReturn($family, null);
        $store->method('getByUsedCredential')->willReturnCallback(static function () use (&$next): ?RefreshSession {
            return $next;
        });
        $store->expects($this->once())->method('replace')->willReturnCallback(
            static function (RefreshSession $expected, RefreshSession $replacement) use (&$next): bool {
                self::assertTrue($expected->getId()->equals($replacement->getId()));
                $next = $replacement;

                return true;
            }
        );
        $sessions = $this->lifecycle($users, $store);
        $responder = new RefreshResponder($this->responder());
        $action = new RefreshAction($this->attempts(), new AccountCookies(), $sessions, $responder);
        $rotated = $action->handle($this->request(self::REFRESH));
        self::assertSame(200, $rotated->getStatusCode());
        self::assertCount(1, $rotated->headers->getCookies());
        self::assertSame(self::COOKIE, $rotated->headers->getCookies()[0]->getName());
        self::assertNotSame(self::REFRESH, $rotated->headers->getCookies()[0]->getValue());
        $conflict = $action->handle($this->request(self::REFRESH));
        self::assertSame(409, $conflict->getStatusCode());
        self::assertSame([], $conflict->headers->getCookies());
    }

    /**
     * Keeps one generic reset acknowledgement and a bounded wait even on an issuance race
     *
     * @phpstan-param list<int> $wait
     */
    #[DataProvider('resetDispatchOutcomes')]
    public function testRequestReset(?Throwable $failure, int $elapsed, int $status, array $wait): void
    {
        $bus = $this->createMock(CommandBus::class);
        $dispatch = $bus->expects($this->once())->method('execute')
            ->with(self::isInstanceOf(RequestPasswordReset::class));
        if ($failure !== null) {
            $dispatch->willThrowException($failure);
        }

        $ticks = [100, 100 + $elapsed];
        $waits = [];
        $action = new RequestPasswordResetAction(
            $bus,
            new RequestPasswordResetResponder($this->responder()),
            static function (true $precise) use (&$ticks): int {
                return (int) array_shift($ticks);
            },
            static function (int $delay) use (&$waits): void {
                $waits[] = $delay;
            }
        );
        $response = $this->submit($action->handle(...), $this->request(null, '{"email":"account@example.test"}'));
        self::assertSame($status, $response->getStatusCode());
        self::assertSame($wait, $waits);
        self::assertSame([], $response->headers->getCookies());
        self::assertStringNotContainsString('private fixture cause', (string) $response->getContent());
        if ($status === 200) {
            self::assertSame('{"status":"success","data":{"accepted":true}}', $response->getContent());
        }
    }

    /**
     * Supplies fast, slow, losing and unconfirmed reset requests
     *
     * @return iterable<array{?Throwable, int, int, list<int>}>
     */
    public static function resetDispatchOutcomes(): iterable
    {
        yield [null, 10_000_000, 200, [240_000]];
        yield [new StateConflict('private fixture cause'), 300_000_000, 200, []];
        yield [new RuntimeException('private fixture cause'), 20_000_000, 500, [230_000]];
    }

    /**
     * Establishes an ordinary session only after the invitation is redeemed
     */
    public function testActivatesOnlyAfterAcceptedPasswordAndCurrentGrant(): void
    {
        $now = $this->clock()->now();
        $email = EmailAddress::fromString(self::EMAIL);
        $user = User::invite(UserId::generate(), $email, $now);
        $raw = ActivationCredential::fromString(self::REFRESH);
        $grant = ActivationGrant::issue(
            ActivationOrigin::PRIVATE_INVITATION,
            $user->getId(),
            $raw,
            $now,
            $now->modify('+1 hour'),
            $email,
            'fixture'
        );
        $claim = CredentialDeliveryClaimToken::generate();
        $grant = $grant->claimDelivery($claim, $now, $now->modify('+30 seconds'))->confirmDelivery($claim, $now);
        $users = $this->createMock(UserRepository::class);
        $users->method('getById')->willReturn($user, null);
        $users->expects($this->once())->method('replaceAuthenticationAuthorityAndAddRefreshSession')->willReturn(true);
        $grants = $this->createStub(ActivationGrantRepository::class);
        $grants->method('getLatestByUserId')->willReturn($grant);
        $grants->method('replace')->willReturn(true);
        $hash = $this->hash();
        $hasher = $this->createMock(PasswordHasher::class);
        $hasher->expects($this->once())->method('hash')->with(' Äbcdef９€ ')->willReturn($hash->toString());
        $auth = new UserAuthentication(
            $users,
            $grants,
            $this->unitOfWork(),
            $this->clock(),
            $this->createStub(LoginThrottle::class),
            new RandomRefreshCredentialGenerator(),
            $hasher,
            $this->createStub(PasswordValidator::class),
            $this->issuer(),
            $hash,
            $this->createStub(EventDispatcher::class)
        );
        $responder = new ActivateInvitationResponder($this->responder());
        $action = new ActivateInvitationAction($this->policy(...), $auth, $responder);
        $mismatch = str_replace(
            '"password_confirmation":"Mismatch9!"',
            '"password_confirmation":"Something8!"',
            $this->redemption($user->getId(), 'Mismatch9!', self::REFRESH)
        );
        $shape = $this->submit($action->handle(...), $this->request(null, $mismatch));
        self::assertSame(400, $shape->getStatusCode());
        self::assertSame(['status' => 'fail', 'data' => [
            'fields' => ['body.password_confirmation' => ['The passwords must match.']]
        ]], json_decode((string) $shape->getContent(), true, flags: JSON_THROW_ON_ERROR));

        $badCredential = $this->submit(
            $action->handle(...),
            $this->request(null, $this->redemption($user->getId(), '', ''))
        );
        self::assertSame(400, $badCredential->getStatusCode());
        self::assertSame(
            ['status' => 'fail', 'data' => ['message' => 'Invalid input.']],
            json_decode((string) $badCredential->getContent(), true, flags: JSON_THROW_ON_ERROR)
        );

        $common = $this->submit(
            $action->handle(...),
            $this->request(null, $this->redemption($user->getId(), 'Fixture1!', self::REFRESH))
        );
        self::assertSame(422, $common->getStatusCode());
        $envelope = json_decode((string) $common->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(
            ['fields' => ['body.password' => [PasswordReplacementForm::RULES['guidance']]]],
            $envelope['data']
        );
        $body = $this->redemption($user->getId(), ' Äbcdef９€ ', self::REFRESH);
        $success = $this->submit($action->handle(...), $this->request(null, $body));
        self::assertSame(200, $success->getStatusCode());
        self::assertCount(2, $success->headers->getCookies());
        self::assertSame(409, $this->submit($action->handle(...), $this->request(null, $body))->getStatusCode());
    }

    /**
     * Expires matched browser cookies only after committed reset and returns no token
     */
    public function testCompletesResetWithoutTreatingBrowserCookieAsProof(): void
    {
        $at = $this->clock()->now();
        $user = $this->activeUser($at);
        $reset = PasswordResetCredential::fromString(str_repeat('c', 64));
        $grant = PasswordResetGrant::issue(
            $user->getId(),
            $reset,
            $at,
            $at->modify('+1 hour'),
            $user->getEmail(),
            'fixture',
            $user->getRecoveryAuthority()
        );
        $claim = CredentialDeliveryClaimToken::generate();
        $grant = $grant->claimDelivery($claim, $at, $at->modify('+30 seconds'))->confirmDelivery($claim, $at);
        $grants = $this->createStub(PasswordResetGrantRepository::class);
        $grants->method('getLatestByUserId')->willReturn($grant);
        $grants->method('replace')->willReturn(true);
        $users = $this->createMock(UserRepository::class);
        $users->method('getById')->willReturn($user);
        $users->method('validateRecoveryAuthority')->willReturn(true);
        $users->expects($this->once())->method('replaceAuthenticationAuthority')->willReturn(true);
        $family = RefreshSession::start(
            RefreshSessionId::generate(),
            $user->getId(),
            RefreshCredential::fromString(self::REFRESH),
            $at,
            $at->modify('+1 day'),
            $at->modify('+2 days'),
            $user->getAuthenticationVersion(),
            false
        );
        $store = $this->createMock(RefreshSessionRepository::class);
        $store->method('getByUsedCredential')->willReturn($family);
        $store->method('getAllActiveByUserId')->willReturn([$family]);
        $store->expects($this->once())->method('replace')
            ->with($family, self::callback(static fn (RefreshSession $session): bool => $session->isRevoked()))
            ->willReturn(true);
        $passwords = $this->passwords($users, $grants, $store);
        $action = new CompletePasswordResetAction(
            $this->policy(...),
            $passwords,
            new AccountCookies(),
            $store,
            new CompletePasswordResetResponder($this->responder())
        );
        $bad = $this->redemption($user->getId(), 'Replacement1!', str_repeat('d', 64));
        $rejected = $this->submit($action->handle(...), $this->request(null, $bad));
        self::assertSame(409, $rejected->getStatusCode());
        self::assertSame([], $rejected->headers->getCookies());
        $weak = $this->redemption($user->getId(), 'weakpass', $reset->toString());
        $rejected = $this->submit($action->handle(...), $this->request(null, $weak));
        self::assertSame(422, $rejected->getStatusCode());
        self::assertSame([], $rejected->headers->getCookies());

        $correct = $this->redemption($user->getId(), 'Replacement1!', $reset->toString());
        $completed = $this->submit($action->handle(...), $this->request(self::REFRESH, $correct));
        self::assertSame('{"status":"success","data":{"completed":true}}', $completed->getContent());
        self::assertCount(2, $completed->headers->getCookies());
        self::assertTrue($completed->headers->getCookies()[0]->isCleared());
        $badOrigin = $this->request(null, $bad);
        $badOrigin->headers->set('Origin', 'https://other.example.test');
        self::assertSame(403, $this->submit($action->handle(...), $badOrigin)->getStatusCode());
    }

    /**
     * Separates current-password field validation from a loss of authenticated User authority
     */
    public function testChangesOnlyCurrentOwnerPassword(): void
    {
        $user = $this->activeUser($this->clock()->now());
        $users = $this->createMock(UserRepository::class);
        $users->expects($this->exactly(3))->method('getById')->with($user->getId())->willReturn($user, $user, null);
        $users->expects($this->once())->method('validateRecoveryAuthority')->willReturn(true);
        $users->expects($this->once())->method('replaceAuthenticationAuthority')->willReturn(true);
        $store = $this->createStub(RefreshSessionRepository::class);
        $store->method('getAllActiveByUserId')->willReturn([]);
        $passwords = $this->passwords($users, $this->createStub(PasswordResetGrantRepository::class), $store);
        $principal = new AuthenticatedUserPrincipal(
            $user->getId(),
            RefreshSessionId::generate(),
            $user->getAuthenticationVersion(),
            [],
            []
        );
        $db = $this->createStub(Connection::class);
        $chargeCount = 0;
        $db->method('transactional')->willReturnCallback(
            static function (callable $work) use ($db, &$chargeCount): mixed {
                ++$chargeCount;

                return $work($db);
            }
        );
        $db->method('fetchOne')->willReturn('[]');
        $input = $this->input($db);
        $remaining = [$principal, $principal, $principal];
        $action = new ChangePasswordAction(
            static function () use (&$remaining, &$chargeCount): AuthenticatedUserPrincipal {
                self::assertGreaterThan(0, $chargeCount);

                return array_shift($remaining) ?? throw new PrincipalResolutionException('private fixture cause');
            },
            $this->policy(...),
            $passwords,
            new ChangePasswordResponder($this->responder())
        );
        $body = '{"current_password":"current","password":"Replacement1!","password_confirmation":"Replacement1!"}';
        $send = function (?string $cookie, string $json) use ($action, $input): JsonResponse {
            $request = $this->request($cookie, $json, 'password/change');

            return AccountActionFixture::submit(
                $input,
                $this->responder(),
                $action->handle(...),
                $request,
                $request
            );
        };

        self::assertSame(400, $send(null, '{}')->getStatusCode());
        self::assertCount(3, $remaining, 'Rejected fields must not resolve bearer authority.');

        $wrong = $send(null, str_replace('"current"', '"mistaken"', $body));
        self::assertSame(422, $wrong->getStatusCode());
        self::assertSame([], $wrong->headers->getCookies());
        self::assertSame([
            'status' => 'fail',
            'data'   => ['fields' => ['body.current_password' => ['Current password is incorrect.']]]
        ], json_decode((string) $wrong->getContent(), true, flags: JSON_THROW_ON_ERROR));

        $expectedChargeCount = $chargeCount + 1;
        $success = $send(self::REFRESH, $body);
        self::assertSame($expectedChargeCount, $chargeCount);
        self::assertSame('{"status":"success","data":{"changed":true}}', $success->getContent());
        self::assertCount(2, $success->headers->getCookies());
        $lost = $send(self::REFRESH, $body);
        self::assertSame(401, $lost->getStatusCode());
        self::assertSame('Bearer', $lost->headers->get('WWW-Authenticate'));
        self::assertStringNotContainsString('current_password', (string) $lost->getContent());
        self::assertSame(401, $send(self::REFRESH, $body)->getStatusCode());
    }

    /**
     * Fails closed on corrupt corpus bytes
     */
    public function testRefusesCorpusChecksumMismatch(): void
    {
        $this->expectException(ServiceUnavailable::class);

        new NewPasswordPolicy('damaged', str_repeat('0', 64));
    }

    /**
     * Rejects a structurally invalid replacement independently of the corpus
     */
    public function testRejectsMissingUnicodeSymbol(): void
    {
        $this->expectException(NewPasswordRejected::class);

        $this->policy()->requireAccepted('Äbcdefgh９');
    }

    /**
     * Builds an in-memory one-entry corpus for policy outcomes
     */
    private function policy(): NewPasswordPolicy
    {
        $data = hash('sha256', 'fixture1!')."\n";

        return new NewPasswordPolicy($data, hash('sha256', $data));
    }

    /**
     * Returns a synthetic package password hash
     */
    private function hash(): PasswordHash
    {
        return PasswordHash::fromString('$2y$10$G5nBtFYwPecKJZV1/bvJI.xS5MN8F/8Dz2mvZRz5VKPc2S.LxLl5.');
    }

    /**
     * Supplies an active user for isolated password mutations
     */
    private function activeUser(DateTimeImmutable $at): User
    {
        $user = User::invite(UserId::generate(), EmailAddress::fromString(self::EMAIL), $at);
        $user->activate($this->hash(), $at);

        return $user;
    }

    /**
     * Encodes a synthetic credential redemption form
     */
    private function redemption(UserId $user, string $password, string $credential): string
    {
        return json_encode([
            'user_id'               => $user->toString(),
            'credential'            => $credential,
            'password'              => $password,
            'password_confirmation' => $password
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * Composes real package password mutations with isolated repositories
     */
    private function passwords(
        UserRepository $users,
        PasswordResetGrantRepository $grants,
        RefreshSessionRepository $store
    ): PasswordManagement {
        $hasher = $this->createStub(PasswordHasher::class);
        $hasher->method('hash')->willReturn($this->hash()->toString());
        $validator = $this->createStub(PasswordValidator::class);
        $validator->method('validate')->willReturnCallback(static fn (string $value): bool => $value === 'current');

        return new PasswordManagement(
            $users,
            $grants,
            new SessionRevocationService($store),
            $this->unitOfWork(),
            $this->clock(),
            $hasher,
            $validator,
            $this->hash(),
            $this->createStub(EventDispatcher::class)
        );
    }

    /**
     * Supplies actual package session logic around test-controlled storage and time
     */
    private function lifecycle(UserRepository $users, RefreshSessionRepository $store): SessionLifecycle
    {
        return new SessionLifecycle(
            $users,
            $store,
            new SessionRevocationService($store),
            $this->unitOfWork(),
            $this->clock(),
            new RandomRefreshCredentialGenerator(),
            $this->issuer(),
            AuthenticationTokenPolicy::starterDefaults(new DateInterval('PT5S')),
            $this->createStub(EventDispatcher::class)
        );
    }

    /**
     * Provides a real package token issuer with an opaque synthetic JWT output
     */
    private function issuer(): TokenIssuer
    {
        $encoder = $this->createStub(TokenEncoder::class);
        $encoder->method('encode')->willReturn(self::ACCESS);

        return new TokenIssuer($encoder, AuthenticationTokenPolicy::starterDefaults(new DateInterval('PT5S')));
    }

    /**
     * Runs the package's isolated account transaction callback
     */
    private function unitOfWork(): TransactionalUnitOfWork
    {
        $unit = $this->createStub(TransactionalUnitOfWork::class);
        $unit->method('commitTransactional')->willReturnCallback(
            static fn (callable $operation): mixed => $operation()
        );

        return $unit;
    }

    /**
     * Provides deterministic browser proof and token time
     */
    private function clock(): Clock
    {
        $clock = $this->createStub(Clock::class);
        $clock->method('now')->willReturn(new DateTimeImmutable('@'.self::NOW));

        return $clock;
    }

    /**
     * Supplies an empty independently committed admission history on each request
     */
    private function attempts(?Connection $db = null): AccountAuthAttempts
    {
        if ($db === null) {
            $db = $this->createStub(Connection::class);
            $db->method('transactional')->willReturnCallback(static fn (callable $work): mixed => $work($db));
            $db->method('fetchOne')->willReturn('[]');
        }

        return new AccountAuthAttempts(new DbalAccountAuthAttempts($db, $this->clock()), str_repeat('a', 64));
    }

    /**
     * Supplies real host and Common input admission
     */
    private function input(?Connection $db = null): AccountRequestAdmission
    {
        return AccountActionFixture::admission(
            new CookieMutationAdmission(self::ORIGIN, str_repeat('k', 32)),
            $this->attempts($db),
            $this->clock(),
            $this->responder()
        );
    }

    /**
     * Runs browser form admission before the selected Action.
     *
     * @param callable(Request): JsonResponse $action
     */
    private function submit(callable $action, Request $request): JsonResponse
    {
        return AccountActionFixture::submit($this->input(), $this->responder(), $action, $request, $request);
    }

    /**
     * Applies the real response projection to fixture outcomes
     */
    private function responder(?SafeHttpDiagnostics $safeHttpDiagnostics = null): AccountResponse
    {
        return new AccountResponse(
            new AccountCookies(),
            $this->clock(),
            new SafeHttpErrorPolicy(true),
            $safeHttpDiagnostics ?? $this->createStub(SafeHttpDiagnostics::class)
        );
    }

    /**
     * Supplies an in-process HTTPS-shaped request, never a network credential
     */
    private function request(?string $refresh, string $body = '{}', string $path = 'refresh'): Request
    {
        $proof = new CookieMutationAdmission(self::ORIGIN, str_repeat('k', 32))->issueProof(self::NONCE, self::NOW);
        $cookie = AccountCookies::NONCE.'='.self::NONCE.($refresh === null ? '' : '; '.self::COOKIE.'='.$refresh);

        return Request::create(self::ORIGIN.'/api/v1/auth/'.$path, 'POST', server: [
            'CONTENT_TYPE'      => 'application/json',
            'HTTP_ORIGIN'       => self::ORIGIN,
            'HTTP_COOKIE'       => $cookie,
            'HTTP_X_CSRF_PROOF' => $proof['proof'],
            'REMOTE_ADDR'       => '192.0.2.1'
        ], content: $body);
    }
}

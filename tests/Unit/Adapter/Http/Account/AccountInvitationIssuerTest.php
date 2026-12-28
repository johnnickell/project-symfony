<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Http\Account;

use App\Adapter\Http\Account\AccountInvitationIssuer;
use App\Adapter\Http\Action\Api\V1\Invitations\IssueInvitationAction;
use App\Adapter\Http\Middleware\AccountRequestAdmission;
use App\Adapter\Http\Responder\Api\V1\Invitations\IssueInvitationResponder;
use App\Adapter\Http\Response\AccountResponse;
use App\Adapter\Persistence\Access\DbalAccountAuthAttempts;
use App\Adapter\Persistence\Access\GuardedAccountCommit;
use App\Adapter\Persistence\Repository\Access\DoctrineRefreshSessionRepository;
use App\Adapter\Persistence\Repository\Access\DoctrineUserRepository;
use App\Adapter\Persistence\Repository\BaseRepository;
use App\Adapter\Security\Access\AccountAuthAttempts;
use App\Adapter\Security\Access\AccountCookies;
use App\Adapter\Security\Access\AccountIdentity;
use App\Adapter\Security\Access\CookieMutationAdmission;
use App\Application\Account\ManagedAccountPolicy;
use App\Tests\Fixture\Account\AccountActionFixture;
use App\Tests\Unit\Adapter\Persistence\Access\MappedAccountRows;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDeliveryId;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationOrigin;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Query\InvitationDeliveryStatusView;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\Authorization\PrincipalPermission;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\Query\CredentialDeliveryAbsent;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\ManagedPolicy;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleName;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRepository;
use Fight\AccessControl\Domain\AccessControl\User\Command\AssignRoleToUser;
use Fight\AccessControl\Domain\AccessControl\User\Command\InvitePendingUser;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\Common\Adapter\Http\Error\SafeHttpDiagnostics;
use Fight\Common\Adapter\Http\Error\SafeHttpErrorPolicy;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Application\Messaging\Event\EventDispatchFailed;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Fight\Common\Application\Repository\TransactionalUnitOfWork;
use Fight\Common\Domain\Messaging\Command\CommandMessage;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Verifies guarded invitation effects and safe failure presentation
 */
#[CoversClass(AccountAuthAttempts::class)]
#[CoversClass(AccountRequestAdmission::class)]
#[CoversClass(CookieMutationAdmission::class)]
#[CoversClass(DbalAccountAuthAttempts::class)]
#[CoversClass(GuardedAccountCommit::class)]
#[CoversClass(ManagedAccountPolicy::class)]
#[CoversClass(AccountInvitationIssuer::class)]
#[CoversClass(IssueInvitationAction::class)]
#[CoversClass(IssueInvitationResponder::class)]
#[CoversClass(BaseRepository::class)]
#[CoversClass(DoctrineUserRepository::class)]
#[CoversClass(DoctrineRefreshSessionRepository::class)]
final class AccountInvitationIssuerTest extends TestCase
{
    use MappedAccountRows;

    private const string ORIGIN = 'https://account.example.test';

    /**
     * Verifies denial and confirmation before any invitation dispatch
     *
     * @param list<string>|null $permissions
     * @param array<string, mixed> $body
     */
    #[DataProvider('denials')]
    public function testDeniedBeforeIssuance(?array $permissions, array $body, int $status): void
    {
        $principal = $permissions === null ? null : $this->principal($permissions);
        $access = $principal === null ? null : new AccountIdentity($principal);
        $clock = $this->createStub(Clock::class);
        $clock->method('now')->willReturn(new DateTimeImmutable('2026-12-02T00:00:00Z'));
        $commands = $this->createMock(CommandBus::class);
        $commands->expects($this->never())->method('execute');
        $roles = $this->createStub(RoleRepository::class);
        $uow = $this->createStub(TransactionalUnitOfWork::class);
        $db = $this->createStub(Connection::class);
        $lockUser = $this->userWriteLock($db);
        $issue = new AccountInvitationIssuer(
            $db,
            $lockUser,
            new GuardedAccountCommit($uow),
            new ManagedAccountPolicy($this->managedPolicy(), $roles),
            $this->createStub(UserRepository::class),
            $roles,
            $commands,
            $this->createStub(QueryBus::class),
            $clock
        );
        $response = $this->submit($issue, $access, $clock, self::request($body));
        self::assertSame($status, $response->getStatusCode());
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    /**
     * Returns representative rejected request and authority pairs
     *
     * @return iterable<string, array{list<string>|null, array<string, mixed>, int}>
     */
    public static function denials(): iterable
    {
        $valid = ['email' => 'person@example.test', 'mode' => 'ordinary'];
        $elevated = ['email' => 'person@example.test', 'mode' => 'super_admin'];
        yield 'anonymous' => [null, $valid, 401];
        yield 'missing invitation authority' => [['READ_USERS'], $valid, 403];
        yield 'privileged mode without elevation authority' => [['INVITE_USERS'], $elevated, 403];
        yield 'elevation needs explicit true' => [['INVITE_USERS', 'ASSIGN_SUPER_ADMIN'], $elevated, 422];
        yield 'email byte limit applies before elevation' => [
            ['INVITE_USERS'],
            ['email' => str_repeat('é', 128), 'mode' => 'super_admin'],
            400
        ];
        yield 'input cannot control role' => [['INVITE_USERS'], $valid + ['role_id' => 'anything'], 400];
        yield 'invalid email' => [['INVITE_USERS'], ['email' => 'not an email', 'mode' => 'ordinary'], 400];
        yield 'managed definition not installed' => [['INVITE_USERS'], $valid, 409];
    }

    /**
     * Reports a caught unexpected failure once without exposing its details
     */
    public function testReportsCaughtIssuanceFailure(): void
    {
        $failure = new RuntimeException('private invitation details');
        $safeHttpDiagnostics = $this->createMock(SafeHttpDiagnostics::class);
        $safeHttpDiagnostics->expects($this->once())->method('report')->with($this->identicalTo($failure));
        $responder = new IssueInvitationResponder(new SafeHttpErrorPolicy(true), $safeHttpDiagnostics);

        $response = $responder->respond($failure);

        self::assertSame(500, $response->getStatusCode());
        self::assertSame(
            ['status' => 'error', 'message' => 'Internal server error.'],
            json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)
        );
    }

    /**
     * Verifies committed state, not the void bus result, controls what can be claimed
     */
    #[DataProvider('outcomes')]
    public function testReconcilesTheTwoCommits(
        string $scenario,
        int $status,
        ?string $membership,
        ?string $audit
    ): void {
        $elevated = $scenario === 'elevated success';
        $actor = $this->principal(['INVITE_USERS', 'ASSIGN_SUPER_ADMIN']);
        $access = new AccountIdentity($actor);
        $now = new DateTimeImmutable('2026-12-02T00:00:00Z');
        $clock = $this->createStub(Clock::class);
        $clock->method('now')->willReturn($now);
        $role = Role::defineManaged(
            $this->managedPolicy()->getRoles()[0]->getId(),
            RoleName::fromString('ROLE_USER'),
            array_map(PermissionId::fromString(...), [
                '01a132ed-a1d6-4a32-a485-18ed67ed70b3', '01a132ed-a1d6-4c4d-8e5e-bd2532f84c46',
                '01a132ed-a1d6-47ed-8bc5-e30129d147af'
            ]),
            $now
        );
        $roles = $this->createStub(RoleRepository::class);
        $policy = new ManagedAccountPolicy($this->managedPolicy(), $roles);
        $admin = $this->managedPolicy()->getRoles()[1];
        $role = $elevated ? Role::defineManaged(
            $admin->getId(),
            $admin->getName(),
            $admin->getPermissionIds(),
            $now
        ) : $role;
        $roles->method('getById')->willReturn($role);
        $roles->method('validateCurrent')->willReturn($scenario !== 'role changed');
        $db = $this->createStub(Connection::class);
        $db->method('isTransactionActive')->willReturn(true);
        $auditPresent = $scenario !== 'audit missing';
        $db->method('fetchOne')->willReturnCallback(
            static fn(string $sql): int|false => !str_contains($sql, 'audit_records') || $auditPresent ? 1 : false
        );
        $target = null;
        $uow = $this->createStub(TransactionalUnitOfWork::class);
        $uow->method('commitTransactional')->willReturnCallback(static fn(callable $work): mixed => $work());
        $commit = new GuardedAccountCommit($uow);
        $users = $this->createStub(UserRepository::class);
        $users->method('getById')->willReturnCallback(static function () use (&$target): ?User {
            return $target;
        });
        $commands = $this->createMock(CommandBus::class);
        $commands->expects($this->once())->method('execute')->willReturnCallback(
            static function (InvitePendingUser $invitation) use ($commit, &$target, $now, $scenario): void {
                if ($scenario === 'suppressed') {
                    return;
                }

                $commit->commitTransactional(static function () use ($invitation, &$target, $now, $scenario): void {
                    if ($scenario === 'address occupied') {
                        throw new StateConflict();
                    }

                    $target = User::invite($invitation->getUserId(), $invitation->getEmail(), $now);
                });
                if ($scenario === 'invitation notification failed') {
                    throw new EventDispatchFailed([]);
                }

                if ($scenario === 'target changed') {
                    $target->assignRole(RoleId::generate(), $now);
                }
            }
        );
        $stoppedAfterInvite = in_array($scenario, ['invitation notification failed', 'suppressed'], true);
        $expectsAssignment = $status === 201 || $status >= 500 && !$stoppedAfterInvite;
        $commands->expects($expectsAssignment ? $this->once() : $this->never())->method('dispatch')->willReturnCallback(
            static function (CommandMessage $message) use ($commit, &$target, $role, $now, $scenario): void {
                $command = $message->payload();
                self::assertInstanceOf(AssignRoleToUser::class, $command);
                self::assertTrue($command->getRoleId()->equals($role->getId()));
                $commit->commitTransactional(static function () use ($command, &$target, $now): void {
                    self::assertTrue($command->getTargetUserId()->equals($target->getId()));
                    $target->assignRole($command->getRoleId(), $now);
                });
                if ($scenario === 'assignment notification failed') {
                    throw new EventDispatchFailed([]);
                }
            }
        );
        $queries = $this->createStub(QueryBus::class);
        $queries->method('fetch')->willReturnCallback(static function () use ($scenario, &$target, $now): object {
            return match ($scenario) {
                'delivery offline' => throw new RuntimeException('private'),
                'delivery missing' => new CredentialDeliveryAbsent(),
                default            => new InvitationDeliveryStatusView(
                    $target->getId(),
                    CredentialDeliveryStatus::PENDING,
                    $now,
                    ActivationDeliveryId::generate(),
                    ActivationOrigin::PRIVATE_INVITATION
                )
            };
        });
        $lockUser = $this->mappedUserWriteLock($db);
        $issue = new AccountInvitationIssuer(
            $db,
            $lockUser,
            $commit,
            $policy,
            $users,
            $roles,
            $commands,
            $queries,
            $clock
        );
        $body = ['email' => 'Person@Example.test', 'mode' => $elevated ? 'super_admin' : 'ordinary'];
        if ($elevated) {
            $body['confirm_super_admin'] = true;
        }

        $response = $this->submit($issue, $access, $clock, self::request($body));
        $data = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];
        self::assertSame($status, $response->getStatusCode());
        self::assertSame($target?->getId()->toString(), $data['user_id'] ?? null);
        self::assertSame($membership, $data['assignment'] ?? null);
        self::assertSame($audit, $data['audit'] ?? null);
        self::assertSame(
            $target === null || str_starts_with($scenario, 'delivery ') ? null : 'pending',
            $data['delivery']['status'] ?? null
        );
    }

    /**
     * Returns distinct persisted and uncertain issuance outcomes
     *
     * @return iterable<array{string, int, ?string, ?string}>
     */
    public static function outcomes(): iterable
    {
        yield ['success', 201, 'confirmed', 'confirmed'];
        yield ['elevated success', 201, 'confirmed', 'confirmed'];
        yield ['invitation notification failed', 503, 'unconfirmed', 'unconfirmed'];
        yield ['assignment notification failed', 503, 'confirmed', 'confirmed'];
        yield ['suppressed', 503, 'unknown', 'unconfirmed'];
        yield ['audit missing', 503, 'confirmed', 'unconfirmed'];
        yield ['delivery missing', 503, 'confirmed', 'confirmed'];
        yield ['delivery offline', 503, 'confirmed', 'unconfirmed'];
        yield ['target changed', 503, 'unconfirmed', 'unconfirmed'];
        yield ['role changed', 409, null, null];
        yield ['address occupied', 409, null, null];
    }

    /**
     * Verifies a rejected scoped check never leaks to the next package transaction
     */
    public function testGuardCannotBeReplacedAndDoesNotLeakAfterAFailure(): void
    {
        $uow = $this->createStub(TransactionalUnitOfWork::class);
        $uow->method('commitTransactional')->willReturnCallback(static fn(callable $work): mixed => $work());
        $uow->method('isClosed')->willReturn(true);
        $commit = new GuardedAccountCommit($uow);
        $deny = static function (): void {
            throw new LogicException('guard still active');
        };
        $noop = static function (): void {
        };
        try {
            $commit->dispatch($deny, static fn() => $commit->dispatch($noop, $noop));
            self::fail('An overlapping check must not replace the original.');
        } catch (LogicException $logicException) {
            self::assertSame('An account commit check is already scoped.', $logicException->getMessage());
        }

        self::assertSame('next', $commit->commitTransactional(static fn(): string => 'next'));
        self::assertTrue($commit->isClosed());
    }

    /**
     * Constructs a live principal with the selected exact permissions
     *
     * @phpstan-param list<string> $permissions
     */
    private function principal(array $permissions): AuthenticatedUserPrincipal
    {
        return new AuthenticatedUserPrincipal(
            UserId::generate(),
            RefreshSessionId::generate(),
            1,
            [],
            array_map(
                static fn(string $name): PrincipalPermission => new PrincipalPermission(
                    PermissionId::generate(),
                    PermissionName::fromString($name)
                ),
                $permissions
            )
        );
    }

    /**
     * Composes the action with isolated browser admission
     */
    private function submit(
        AccountInvitationIssuer $issue,
        ?AccountIdentity $identity,
        Clock $clock,
        Request $request
    ): JsonResponse {
        $connection = $this->createStub(Connection::class);
        $connection->method('transactional')
            ->willReturnCallback(static fn(callable $work): mixed => $work($connection));
        $connection->method('fetchOne')->willReturn('[]');
        $attempts = new AccountAuthAttempts(new DbalAccountAuthAttempts($connection, $clock), str_repeat('a', 64));
        $transport = new CookieMutationAdmission(self::ORIGIN, str_repeat('b', 64));

        $policy = new SafeHttpErrorPolicy(true);
        $diagnostics = $this->createStub(SafeHttpDiagnostics::class);
        $action = new IssueInvitationAction($attempts, $issue, new IssueInvitationResponder($policy, $diagnostics));

        $response = new AccountResponse(new AccountCookies(), $clock, $policy, $diagnostics);

        return AccountActionFixture::submitForIdentity(
            AccountActionFixture::admission($transport, $attempts, $clock, $response),
            $response,
            $identity,
            $action->handle(...),
            $request,
            $request,
            $identity
        );
    }

    /**
     * Creates a same-origin request with the supplied invitation fields
     *
     * @param array<string, mixed> $body
     */
    private static function request(array $body): Request
    {
        return Request::create(self::ORIGIN.'/api/v1/invitations', 'POST', server: [
            'HTTP_ORIGIN' => self::ORIGIN, 'CONTENT_TYPE' => 'application/json'
        ], content: json_encode($body, JSON_THROW_ON_ERROR));
    }

    /**
     * Loads the same managed definitions as the application container
     */
    private function managedPolicy(): ManagedPolicy
    {
        $container = new ContainerBuilder();
        new PhpFileLoader($container, new FileLocator(dirname(__DIR__, 5).'/config/access'))->load('policy.php');

        $policy = $container->get(ManagedPolicy::class);
        self::assertInstanceOf(ManagedPolicy::class, $policy);

        return $policy;
    }
}

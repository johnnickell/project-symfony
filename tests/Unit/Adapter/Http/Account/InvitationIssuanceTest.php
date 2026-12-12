<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Http\Account;

use App\Adapter\Http\Account\InvitationIssuance;
use App\Adapter\Http\Action\Api\Invitation\IssueInvitationAction;
use App\Adapter\Http\Input\Account\AccountAuthInput;
use App\Adapter\Http\Responder\Api\Invitation\IssueInvitationResponder;
use App\Adapter\Http\Security\Account\AccountAuthAttempts;
use App\Adapter\Http\Security\Account\CookieMutationAdmission;
use App\Adapter\Http\Security\Account\ProtectedAccountAccess;
use App\Adapter\Persistence\Account\DbalAccountAuthAttempts;
use App\Adapter\Persistence\Account\DbalCatalog;
use App\Adapter\Persistence\Account\GuardedAccountCommit;
use App\Adapter\Persistence\Repository\Account\DoctrineRefreshSessionRepository;
use App\Adapter\Persistence\Repository\Account\DoctrineUserRepository;
use App\Adapter\Persistence\Repository\BaseRepository;
use App\Application\Account\HumanAccountPolicy;
use App\Tests\Unit\Adapter\Persistence\Account\MappedAccountRows;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDeliveryId;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationOrigin;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Query\InvitationDeliveryStatusView;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditEvidenceRepository;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\Authorization\PrincipalPermission;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\Query\CredentialDeliveryAbsent;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionRepository;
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
use Fight\Common\Adapter\Http\Error\SafeHttpErrorPolicy;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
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
use Symfony\Component\HttpFoundation\Request;

/**
 * Verifies guarded invitation effects and safe failure presentation
 */
#[CoversClass(AccountAuthAttempts::class)]
#[CoversClass(AccountAuthInput::class)]
#[CoversClass(CookieMutationAdmission::class)]
#[CoversClass(DbalAccountAuthAttempts::class)]
#[CoversClass(DbalCatalog::class)]
#[CoversClass(GuardedAccountCommit::class)]
#[CoversClass(HumanAccountPolicy::class)]
#[CoversClass(InvitationIssuance::class)]
#[CoversClass(IssueInvitationAction::class)]
#[CoversClass(IssueInvitationResponder::class)]
#[CoversClass(ProtectedAccountAccess::class)]
#[CoversClass(BaseRepository::class)]
#[CoversClass(DoctrineUserRepository::class)]
#[CoversClass(DoctrineRefreshSessionRepository::class)]
final class InvitationIssuanceTest extends TestCase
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
        $access = new ProtectedAccountAccess(
            static fn(): AuthenticatedUserPrincipal => $principal ?? throw new AuthenticationRequired()
        );
        $clock = $this->createStub(Clock::class);
        $clock->method('now')->willReturn(new DateTimeImmutable('2026-12-02T00:00:00Z'));
        $commands = $this->createMock(CommandBus::class);
        $commands->expects($this->never())->method('execute');
        $roles = $this->createStub(RoleRepository::class);
        $uow = $this->createStub(TransactionalUnitOfWork::class);
        $db = $this->createStub(Connection::class);
        [$lockUser, $lockSession] = $this->authorityLocks($db);
        $issue = new InvitationIssuance(
            $db,
            $lockUser,
            $lockSession,
            new GuardedAccountCommit($uow),
            $this->policy($roles),
            $access,
            $this->createStub(UserRepository::class),
            $roles,
            $commands,
            $this->createStub(QueryBus::class),
            $clock
        );
        $response = $this->action($issue, $access, $clock)->handle(self::request($body));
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
        yield 'input cannot control role' => [['INVITE_USERS'], $valid + ['role_id' => 'anything'], 400];
        yield 'invalid email' => [['INVITE_USERS'], ['email' => 'not an email', 'mode' => 'ordinary'], 400];
        yield 'managed definition not installed' => [['INVITE_USERS'], $valid, 409];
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
        $elevated = $scenario === 'elevation removed';
        $actor = $this->principal(['INVITE_USERS', 'ASSIGN_SUPER_ADMIN']);
        $reads = 0;
        $initialReads = $elevated ? 2 : 1;
        $principal = match ($scenario) {
            'bearer changed' => $this->principal(['INVITE_USERS']),
            'elevation removed' => new AuthenticatedUserPrincipal(
                $actor->getUserId(),
                $actor->getRefreshSessionId(),
                1,
                [],
                [$actor->getPermissions()[0]]
            ),
            default => $actor
        };
        $access = new ProtectedAccountAccess(
            static function () use ($actor, $principal, $initialReads, &$reads): AuthenticatedUserPrincipal {
                return ++$reads <= $initialReads ? $actor : $principal;
            }
        );
        $now = new DateTimeImmutable('2026-12-02T00:00:00Z');
        $clock = $this->createStub(Clock::class);
        $clock->method('now')->willReturn($now);
        $role = Role::defineManaged(
            RoleId::fromString(HumanAccountPolicy::ROLE_IDS['ROLE_USER']),
            RoleName::fromString('ROLE_USER'),
            array_map(PermissionId::fromString(...), [
                '01a132ed-a1d6-4a32-a485-18ed67ed70b3', '01a132ed-a1d6-4c4d-8e5e-bd2532f84c46',
                '01a132ed-a1d6-47ed-8bc5-e30129d147af'
            ]),
            $now
        );
        $roles = $this->createStub(RoleRepository::class);
        $managed = [];
        $roles->method('add')->willReturnCallback(static function (Role $role) use (&$managed): void {
            $managed[$role->getId()->toString()] = $role;
        });
        $policy = $this->policy($roles);
        $policy->initialize($now, SystemId::generate());
        $roles->method('getById')->willReturn(
            $elevated ? $managed[HumanAccountPolicy::ROLE_IDS[Role::SUPER_ADMIN_NAME]] : $role
        );
        $roles->method('validateCurrent')->willReturn($scenario !== 'role changed');
        $db = $this->createStub(Connection::class);
        $db->method('isTransactionActive')->willReturn(true);
        $db->method('fetchOne')->willReturnCallback(static function (string $sql) use ($scenario): int|false {
            if (str_contains($sql, 'account_first_admin')) {
                return $scenario === 'bootstrap reserved' ? 1 : false;
            }

            return !str_contains($sql, 'account_audit') || $scenario !== 'audit missing' ? 1 : false;
        });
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

                $commit->commitTransactional(static function () use ($invitation, &$target, $now): void {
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
        $missingId = match ($scenario) {
            'actor gone'   => $actor->getUserId()->toString(),
            'session gone' => $actor->getRefreshSessionId()->toString(),
            default        => null
        };
        [$lockUser, $lockSession] = $this->mappedIdLocks($db, $missingId);
        $issue = new InvitationIssuance(
            $db,
            $lockUser,
            $lockSession,
            $commit,
            $policy,
            $access,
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

        $response = $this->action($issue, $access, $clock)->handle(self::request($body));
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
        yield ['invitation notification failed', 503, 'unconfirmed', 'unconfirmed'];
        yield ['assignment notification failed', 503, 'confirmed', 'confirmed'];
        yield ['suppressed', 503, 'unknown', 'unconfirmed'];
        yield ['audit missing', 503, 'confirmed', 'unconfirmed'];
        yield ['delivery missing', 503, 'confirmed', 'confirmed'];
        yield ['delivery offline', 503, 'confirmed', 'unconfirmed'];
        yield ['target changed', 503, 'unconfirmed', 'unconfirmed'];
        yield ['bootstrap reserved', 409, null, null];
        yield ['role changed', 409, null, null];
        yield ['actor gone', 401, null, null];
        yield ['session gone', 401, null, null];
        yield ['bearer changed', 403, null, null];
        yield ['elevation removed', 403, null, null];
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
     * Constructs the installation policy without writing its catalog
     */
    private function policy(RoleRepository $roles): HumanAccountPolicy
    {
        return new HumanAccountPolicy(
            $this->createStub(PermissionRepository::class),
            $roles,
            $this->createStub(AuditEvidenceRepository::class)
        );
    }

    /**
     * Composes the action with isolated browser admission
     */
    private function action(
        InvitationIssuance $issue,
        ProtectedAccountAccess $access,
        Clock $clock
    ): IssueInvitationAction {
        $connection = $this->createStub(Connection::class);
        $connection->method('transactional')
            ->willReturnCallback(static fn(callable $work): mixed => $work($connection));
        $connection->method('fetchOne')->willReturn('[]');
        $attempts = new AccountAuthAttempts(new DbalAccountAuthAttempts($connection, $clock), str_repeat('a', 64));
        $transport = new CookieMutationAdmission(self::ORIGIN, str_repeat('b', 64));

        return new IssueInvitationAction(
            $access,
            new AccountAuthInput($transport, $attempts, $clock),
            $attempts,
            $issue,
            new IssueInvitationResponder(new SafeHttpErrorPolicy(true))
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
}

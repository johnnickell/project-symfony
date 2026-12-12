<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Http\Account;

use App\Adapter\Http\Account\AccountAdministrationCommit;
use App\Adapter\Http\Account\UserAdministration;
use App\Adapter\Http\Account\UserLifecycleOperation;
use App\Adapter\Http\Action\Api\User\AssignUserRoleAction;
use App\Adapter\Http\Action\Api\User\DisableUserAction;
use App\Adapter\Http\Action\Api\User\EnableUserAction;
use App\Adapter\Http\Action\Api\User\RemoveUserRoleAction;
use App\Adapter\Http\Action\Api\User\RestoreUserAction;
use App\Adapter\Http\Input\Account\AccountAuthInput;
use App\Adapter\Http\Responder\Api\User\AssignUserRoleResponder;
use App\Adapter\Http\Responder\Api\User\DisableUserResponder;
use App\Adapter\Http\Responder\Api\User\EnableUserResponder;
use App\Adapter\Http\Responder\Api\User\RemoveUserRoleResponder;
use App\Adapter\Http\Responder\Api\User\RestoreUserResponder;
use App\Adapter\Http\Response\AccountResponse;
use App\Adapter\Http\Security\Account\AccountAuthAttempts;
use App\Adapter\Http\Security\Account\AccountCookies;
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
use Doctrine\DBAL\Result;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditEvidenceRepository;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\Authorization\PrincipalPermission;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionRepository;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleName;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRepository;
use Fight\AccessControl\Domain\AccessControl\User\Command\AssignRoleToUser;
use Fight\AccessControl\Domain\AccessControl\User\Command\DisableUser;
use Fight\AccessControl\Domain\AccessControl\User\Command\EnableUser;
use Fight\AccessControl\Domain\AccessControl\User\Command\RemoveRoleFromUser;
use Fight\AccessControl\Domain\AccessControl\User\Command\RestoreUser;
use Fight\AccessControl\Domain\AccessControl\User\PasswordHash;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\Common\Adapter\Http\Error\SafeHttpErrorPolicy;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Application\Repository\TransactionalUnitOfWork;
use Fight\Common\Domain\Messaging\Command\Command;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Checks that denial never reaches the released business mutation
 */
#[CoversClass(AccountAdministrationCommit::class)]
#[CoversClass(AccountAuthInput::class)]
#[CoversClass(AccountAuthAttempts::class)]
#[CoversClass(AccountCookies::class)]
#[CoversClass(DisableUserAction::class)]
#[CoversClass(EnableUserAction::class)]
#[CoversClass(RestoreUserAction::class)]
#[CoversClass(AssignUserRoleAction::class)]
#[CoversClass(RemoveUserRoleAction::class)]
#[CoversClass(DisableUserResponder::class)]
#[CoversClass(EnableUserResponder::class)]
#[CoversClass(RestoreUserResponder::class)]
#[CoversClass(AssignUserRoleResponder::class)]
#[CoversClass(RemoveUserRoleResponder::class)]
#[CoversClass(CookieMutationAdmission::class)]
#[CoversClass(DbalAccountAuthAttempts::class)]
#[CoversClass(DbalCatalog::class)]
#[CoversClass(GuardedAccountCommit::class)]
#[CoversClass(HumanAccountPolicy::class)]
#[CoversClass(ProtectedAccountAccess::class)]
#[CoversClass(AccountResponse::class)]
#[CoversClass(UserAdministration::class)]
#[CoversClass(UserLifecycleOperation::class)]
#[CoversClass(BaseRepository::class)]
#[CoversClass(DoctrineUserRepository::class)]
#[CoversClass(DoctrineRefreshSessionRepository::class)]
final class UserAdministrationTest extends TestCase
{
    use MappedAccountRows;

    private const string ORIGIN = 'https://user-admin.example.test';

    /**
     * Invokes each supported lifecycle command only inside current authority and target locks
     *
     * @phpstan-param array<string, mixed> $body
     * @phpstan-param class-string<Command>|null $command
     */
    #[DataProvider('lifecycleIntents')]
    public function testLifecycleUsesExactIntentBeforeMutating(
        string $operation,
        array $body,
        ?string $command,
        int $status
    ): void {
        $life = UserLifecycleOperation::from($operation);
        $target = $this->target();
        $actor = $this->principal($life->permission());
        [$action] = $this->actions($target, null, $actor, $command, operation: $operation);
        $response = $action->handle($this->request('POST', $body), $target->getId()->toString());
        self::assertSame($status, $response->getStatusCode());
        if ($status === 200) {
            self::assertSame('{"status":"success","data":null}', $response->getContent());
        }
    }

    /**
     * Supplies the supported commands and unconfirmed or unsupported alternatives
     *
     * @return iterable<array{string, array<string, mixed>, class-string<Command>|null, int}>
     */
    public static function lifecycleIntents(): iterable
    {
        yield ['disable', ['confirm' => true], DisableUser::class, 200];
        yield ['enable', ['confirm' => true], EnableUser::class, 200];
        yield ['restore', ['confirm' => true, 'restoration_state' => 'active'], RestoreUser::class, 200];
        yield ['restore', ['confirm' => true, 'restoration_state' => 'pending_activation'], RestoreUser::class, 200];
        yield ['restore', ['confirm' => true, 'restoration_state' => 'disabled'], null, 400];
        yield ['disable', ['confirm' => false], null, 400];
        yield ['enable', ['confirm' => true, 'user_id' => 'other'], null, 400];
    }

    /**
     * Rejects self, unavailable target, and privileges lost between admission and package work
     */
    public function testLifecycleChecksLiveActorAndTargetUnderTheFence(): void
    {
        $target = $this->target();
        $actor = $this->principal('DISABLE_USERS');
        $request = fn(): Request => $this->request('POST', ['confirm' => true]);
        $id = $target->getId()->toString();
        [$self] = $this->actions($target, null, $actor, null);
        self::assertSame(409, $self->handle($request(), $actor->getUserId()->toString())->getStatusCode());
        [$wrong] = $this->actions($target, null, $actor, null);
        self::assertSame(409, $wrong->handle($request(), UserId::generate()->toString())->getStatusCode());
        [$unlocked] = $this->actions($target, null, $actor, null, unlocked: $actor->getUserId());
        self::assertSame(401, $unlocked->handle($request(), $id)->getStatusCode());
        [$sessionGone] = $this->actions($target, null, $actor, null, unlocked: $actor->getRefreshSessionId());
        self::assertSame(401, $sessionGone->handle($request(), $id)->getStatusCode());
        [$replaced] = $this->actions($target, null, $actor, null, later: $this->principal('DISABLE_USERS'));
        self::assertSame(403, $replaced->handle($request(), $id)->getStatusCode());
        $withoutRights = new AuthenticatedUserPrincipal(
            $actor->getUserId(),
            $actor->getRefreshSessionId(),
            1,
            [],
            []
        );
        [$lostPermission] = $this->actions($target, null, $actor, null, later: $withoutRights);
        self::assertSame(403, $lostPermission->handle($request(), $id)->getStatusCode());
    }

    /**
     * Resolves exact assignment rights and rejects an invalid target, role or elevation intent
     *
     * @phpstan-param array<string, mixed> $body
     * @phpstan-param class-string<Command>|null $command
     */
    #[DataProvider('assignmentIntents')]
    public function testAssignmentGuards(string $kind, bool $assign, array $body, ?string $command, int $status): void
    {
        $role = in_array($kind, ['elevated', 'no-elevation-permission'], true) ? $this->adminRole() : Role::define(
            RoleId::generate(),
            RoleName::fromString('ROLE_SAMPLE'),
            [],
            new DateTimeImmutable()
        );
        $target = $this->target($kind !== 'pending');
        $actor = $this->principal('MANAGE_USER_ROLES', ...($kind === 'elevated' ? ['ASSIGN_SUPER_ADMIN'] : []));
        $roleId = $kind === 'mismatched' || $kind === 'missing' ? RoleId::generate() : $role->getId();
        [, $action] = $this->actions($target, $kind === 'missing' ? null : $role, $actor, $command, assigning: $assign);
        $id = $kind === 'self' ? $actor->getUserId() : $target->getId();
        $method = $assign ? 'PUT' : 'DELETE';
        $response = $action->handle($this->request($method, $body), $id->toString(), $roleId->toString());
        self::assertSame($status, $response->getStatusCode());
    }

    /**
     * Supplies ordinary assignment, removal and the protected elevation boundary
     *
     * @return iterable<array{string, bool, array<string, mixed>, class-string<Command>|null, int}>
     */
    public static function assignmentIntents(): iterable
    {
        yield ['ordinary', true, ['confirm' => true], AssignRoleToUser::class, 200];
        yield ['ordinary', false, ['confirm' => true], RemoveRoleFromUser::class, 200];
        yield ['ordinary', false, ['confirm' => false], null, 400];
        yield ['ordinary', true, ['confirm' => true, 'confirm_super_admin' => 'true'], null, 400];
        yield ['missing', true, ['confirm' => true], null, 404];
        yield ['mismatched', true, ['confirm' => true], null, 409];
        yield ['pending', true, ['confirm' => true], null, 409];
        yield ['self', true, ['confirm' => true], null, 409];
        yield ['elevated', false, ['confirm' => true], null, 409];
        yield ['elevated', true, ['confirm' => true], null, 400];
        yield ['no-elevation-permission', true, ['confirm' => true, 'confirm_super_admin' => true], null, 403];
        yield ['elevated', true, ['confirm' => true, 'confirm_super_admin' => true], null, 409];
    }

    /**
     * Fails closed before disabling an elevated target if the managed definition is inconsistent
     */
    public function testInvalidAdminDefinitionPreventsDisablingItsMember(): void
    {
        $target = $this->target();
        $role = $this->adminRole();
        $target->assignRole($role->getId(), new DateTimeImmutable());
        [$action] = $this->actions($target, $role, $this->principal('DISABLE_USERS'), null);
        self::assertSame(409, $action->handle(
            $this->request('POST', ['confirm' => true]),
            $target->getId()->toString()
        )->getStatusCode());
    }

    /**
     * Protects the last installed administrator while allowing another to be disabled
     */
    public function testLastAdminCheckUsesTheAuthoritativeManagedDefinition(): void
    {
        $captured = [];
        $roles = $this->createStub(RoleRepository::class);
        $roles->method('add')->willReturnCallback(static function (Role $role) use (&$captured): void {
            $captured[$role->getName()->toString()] = $role;
        });
        $policy = new HumanAccountPolicy(
            $this->createStub(PermissionRepository::class),
            $roles,
            $this->createStub(AuditEvidenceRepository::class)
        );
        $policy->initialize(new DateTimeImmutable(), SystemId::generate());

        $admin = $captured[Role::SUPER_ADMIN_NAME];
        $target = $this->target();
        $target->assignRole($admin->getId(), new DateTimeImmutable());

        $actor = $this->principal('DISABLE_USERS', 'MANAGE_USER_ROLES', 'ASSIGN_SUPER_ADMIN');
        $id = $target->getId()->toString();
        [$last] = $this->actions($target, $admin, $actor, null, otherAdmin: false);
        $disable = fn(): Request => $this->request('POST', ['confirm' => true]);
        self::assertSame(409, $last->handle($disable(), $id)->getStatusCode());
        [$notLast] = $this->actions($target, $admin, $actor, DisableUser::class);
        self::assertSame(200, $notLast->handle($disable(), $id)->getStatusCode());
        [, $assign] = $this->actions($target, $admin, $actor, AssignRoleToUser::class);
        $confirmed = $this->request('PUT', ['confirm' => true, 'confirm_super_admin' => true]);
        self::assertSame(200, $assign->handle($confirmed, $id, $admin->getId()->toString())->getStatusCode());
    }

    /**
     * Confirms an authorized assignment to an unknown User does not dispatch a business write
     */
    public function testAssignmentToMissingUserReturnsNotFound(): void
    {
        [, $action] = $this->actions($this->target(), null, $this->principal('MANAGE_USER_ROLES'), null);
        $request = $this->request('PUT', ['confirm' => true]);
        $response = $action->handle($request, UserId::generate()->toString(), RoleId::generate()->toString());
        self::assertSame(404, $response->getStatusCode());
    }

    /**
     * Builds the HTTP actions around a transaction double that verifies the released mutation boundary
     *
     * @phpstan-param class-string<Command>|null $expected
     *
     * @return array{DisableUserAction|EnableUserAction|RestoreUserAction, AssignUserRoleAction|RemoveUserRoleAction}
     */
    private function actions(
        User $target,
        ?Role $role,
        AuthenticatedUserPrincipal $actor,
        ?string $expected,
        ?AuthenticatedUserPrincipal $later = null,
        UserId|RefreshSessionId|null $unlocked = null,
        bool $otherAdmin = true,
        string $operation = 'disable',
        bool $assigning = true
    ): array {
        $reads = 0;
        $principal = static function () use ($actor, $later, &$reads): AuthenticatedUserPrincipal {
            return ++$reads === 1 ? $actor : ($later ?? $actor);
        };
        $access = new ProtectedAccountAccess($principal);
        $users = $this->createStub(UserRepository::class);
        $users->method('getById')->willReturnCallback(
            static fn(UserId $id): ?User => $target->getId()->equals($id) ? $target : null
        );
        $roles = $this->createStub(RoleRepository::class);
        $roles->method('getById')->willReturn($role);
        $connection = $this->createStub(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $locks = [];
        $connection->method('fetchOne')->willReturnCallback(static function (string $sql) use (
            $otherAdmin,
            &$locks
        ): int|false {
            if (str_contains($sql, 'account_catalog_fence')) {
                $locks[] = 'catalog';
            }

            return !str_contains($sql, 'JSON_CONTAINS') || $otherAdmin ? 1 : false;
        });
        $connection->method('executeQuery')->willReturnCallback(
            function (string $sql, array $params) use ($unlocked, &$locks): Result {
                self::assertMatchesRegularExpression(
                    '/^SELECT \w+\.id AS \w+ FROM \w+ \w+ WHERE \w+\.id = \? FOR UPDATE$/',
                    $sql
                );
                $id = $params[0];
                $locks[] = $id;

                if ($id === $unlocked?->toString()) {
                    return $this->scalarResult();
                }

                return $this->projectedResult($sql, ['id' => $id]);
            }
        );
        $work = $this->createStub(TransactionalUnitOfWork::class);
        $work->method('commitTransactional')->willReturnCallback(static fn(callable $operation): mixed => $operation());
        $guard = new GuardedAccountCommit($work);
        $bus = $this->createStub(CommandBus::class);
        $bus->method('execute')->willReturnCallback(static function (Command $command) use (
            $guard,
            $expected,
            $actor,
            $target,
            &$locks
        ): void {
            $guard->commitTransactional(static function () use ($command, $expected, $actor, $target, &$locks): void {
                self::assertNotNull($expected, 'A denied command must not reach the business mutation.');
                self::assertInstanceOf($expected, $command);
                self::assertSame([
                    'catalog', $actor->getUserId()->toString(), $actor->getRefreshSessionId()->toString(),
                    $target->getId()->toString()
                ], $locks);
            });
        });
        [$lockUser, $lockSession] = $this->authorityLocks($connection);
        $administration = new UserAdministration(
            $connection,
            new AccountAdministrationCommit($connection, $lockUser, $lockSession, $access, $guard, $bus),
            new HumanAccountPolicy(
                $this->createStub(PermissionRepository::class),
                $roles,
                $this->createStub(AuditEvidenceRepository::class)
            ),
            $access,
            $users,
            $roles
        );
        $clock = $this->createStub(Clock::class);
        $transport = new CookieMutationAdmission(self::ORIGIN, str_repeat('a', 64));
        $input = new AccountAuthInput($transport, new AccountAuthAttempts(
            new DbalAccountAuthAttempts($connection, $clock),
            str_repeat('b', 64)
        ), $clock);
        $responder = new AccountResponse(new AccountCookies(), $clock, new SafeHttpErrorPolicy());

        $assign = new AssignUserRoleResponder($responder);
        $remove = new RemoveUserRoleResponder($responder);
        $restore = new RestoreUserResponder($responder);

        $roleAction = $assigning ? new AssignUserRoleAction($access, $input, $administration, $assign) : null;
        $roleAction ??= new RemoveUserRoleAction($access, $input, $administration, $remove);

        return [
            match ($operation) {
                'enable' => new EnableUserAction($access, $input, $administration, new EnableUserResponder($responder)),
                'restore' => new RestoreUserAction($access, $input, $administration, $restore),
                default => new DisableUserAction($access, $input, $administration, new DisableUserResponder($responder))
            },
            $roleAction
        ];
    }

    /**
     * Supplies a deliberately incomplete Super Admin definition for fail-closed checks
     */
    private function adminRole(): Role
    {
        return Role::defineManaged(
            RoleId::fromString(HumanAccountPolicy::ROLE_IDS[Role::SUPER_ADMIN_NAME]),
            RoleName::fromString(Role::SUPER_ADMIN_NAME),
            [],
            new DateTimeImmutable()
        );
    }

    /**
     * Builds a fresh actor UID and session for the listed rights
     */
    private function principal(string ...$permissions): AuthenticatedUserPrincipal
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
     * Provides an isolated target profile in the chosen activation state
     */
    private function target(bool $active = true): User
    {
        $now = new DateTimeImmutable();
        $user = User::invite(UserId::generate(), EmailAddress::fromString('synthetic@example.test'), $now);
        if ($active) {
            $hash = PasswordHash::fromString('$2y$10$G5nBtFYwPecKJZV1/bvJI.xS5MN8F/8Dz2mvZRz5VKPc2S.LxLl5.');
            $user->activate($hash, $now);
        }

        return $user;
    }

    /**
     * Sends a same-origin synthetic JSON intent to the Action
     *
     * @phpstan-param array<string, mixed> $body
     */
    private function request(string $method, array $body): Request
    {
        return Request::create(self::ORIGIN, $method, server: [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ORIGIN' => self::ORIGIN
        ], content: json_encode($body, JSON_THROW_ON_ERROR));
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Http\Account;

use App\Adapter\Http\Account\UserAdministration;
use App\Adapter\Http\Action\Api\V1\Users\DisableUserAction;
use App\Adapter\Http\Action\Api\V1\Users\EnableUserAction;
use App\Adapter\Http\Action\Api\V1\Users\RestoreUserAction;
use App\Adapter\Http\Action\Api\V1\Users\Roles\AssignUserRoleAction;
use App\Adapter\Http\Action\Api\V1\Users\Roles\RemoveUserRoleAction;
use App\Adapter\Http\Middleware\AccountRequestAdmission;
use App\Adapter\Http\Responder\Api\V1\Users\ChangeUserLifecycleResponder;
use App\Adapter\Http\Responder\Api\V1\Users\Roles\ChangeUserRoleResponder;
use App\Adapter\Http\Response\AccountResponse;
use App\Adapter\Persistence\Access\AccountCatalogWriteLock;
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
use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\Authorization\PrincipalPermission;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\ManagedPolicy;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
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
use Fight\Common\Adapter\Http\Error\SafeHttpDiagnostics;
use Fight\Common\Adapter\Http\Error\SafeHttpErrorPolicy;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Application\Repository\TransactionalUnitOfWork;
use Fight\Common\Domain\Messaging\Command\Command;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Checks that denial never reaches the released business mutation
 */
#[CoversClass(AccountRequestAdmission::class)]
#[CoversClass(AccountAuthAttempts::class)]
#[CoversClass(AccountCookies::class)]
#[CoversClass(DisableUserAction::class)]
#[CoversClass(EnableUserAction::class)]
#[CoversClass(RestoreUserAction::class)]
#[CoversClass(AssignUserRoleAction::class)]
#[CoversClass(RemoveUserRoleAction::class)]
#[CoversClass(ChangeUserLifecycleResponder::class)]
#[CoversClass(ChangeUserRoleResponder::class)]
#[CoversClass(CookieMutationAdmission::class)]
#[CoversClass(DbalAccountAuthAttempts::class)]
#[CoversClass(AccountCatalogWriteLock::class)]
#[CoversClass(GuardedAccountCommit::class)]
#[CoversClass(ManagedAccountPolicy::class)]
#[CoversClass(AccountResponse::class)]
#[CoversClass(UserAdministration::class)]
#[CoversClass(BaseRepository::class)]
#[CoversClass(DoctrineUserRepository::class)]
#[CoversClass(DoctrineRefreshSessionRepository::class)]
final class UserAdministrationTest extends TestCase
{
    use MappedAccountRows;

    private const string ORIGIN = 'https://user-admin.example.test';

    /**
     * Dispatches the exact lifecycle command after permission and confirmation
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
        $target = $this->target();
        $actor = $this->principal(strtoupper($operation).'_USERS');
        [$action] = $this->actions($target, null, $actor, $command, operation: $operation);
        $response = $action($this->request('POST', $body), $target->getId()->toString());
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
        yield ['restore', ['confirm' => true], null, 400];
        yield ['disable', ['confirm' => false], null, 400];
        yield ['enable', ['confirm' => true, 'user_id' => 'other'], null, 400];
    }

    /**
     * Rejects self, unavailable targets, and missing operation permission
     */
    public function testLifecycleUsesRequestAdmissionAndAnExactTarget(): void
    {
        $target = $this->target();
        $actor = $this->principal('DISABLE_USERS');
        $request = fn(): Request => $this->request('POST', ['confirm' => true]);
        $id = $target->getId()->toString();
        [$self] = $this->actions($target, null, $actor, null);
        self::assertSame(409, $self($request(), $actor->getUserId()->toString())->getStatusCode());
        [$wrong] = $this->actions($target, null, $actor, null);
        self::assertSame(409, $wrong($request(), UserId::generate()->toString())->getStatusCode());
        $enabler = $this->principal('ENABLE_USERS');
        [$enable] = $this->actions($target, null, $enabler, null, operation: 'enable');
        self::assertSame(409, $enable($request(), $enabler->getUserId()->toString())->getStatusCode());
        self::assertSame(409, $enable($request(), UserId::generate()->toString())->getStatusCode());
        [$restore] = $this->actions($target, null, $this->principal('RESTORE_USERS'), null, operation: 'restore');
        $restoreRequest = $this->request('POST', ['confirm' => true, 'restoration_state' => 'active']);
        self::assertSame(409, $restore($restoreRequest, UserId::generate()->toString())->getStatusCode());
        $withoutRights = new AuthenticatedUserPrincipal(
            $actor->getUserId(),
            $actor->getRefreshSessionId(),
            1,
            [],
            []
        );
        [$denied] = $this->actions($target, null, $withoutRights, null);
        self::assertSame(403, $denied($request(), $id)->getStatusCode());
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
        $response = $action($this->request($method, $body), $id->toString(), $roleId->toString());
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
     * Dispatches disablement even when the target's installed managed Role definition is incomplete
     */
    public function testDisablementDoesNotRequireManagedRoleDefinition(): void
    {
        $target = $this->target();
        $role = $this->adminRole();
        $target->assignRole($role->getId(), new DateTimeImmutable());
        [$action] = $this->actions($target, $role, $this->principal('DISABLE_USERS'), DisableUser::class);
        self::assertSame(200, $action(
            $this->request('POST', ['confirm' => true]),
            $target->getId()->toString()
        )->getStatusCode());
    }

    /**
     * Resolves the installed elevated definition for assignment
     */
    public function testElevationUsesTheAuthoritativeManagedDefinition(): void
    {
        $definition = $this->managedPolicy()->getRoles()[1];
        $admin = Role::defineManaged(
            $definition->getId(),
            $definition->getName(),
            $definition->getPermissionIds(),
            new DateTimeImmutable()
        );
        $target = $this->target();
        $target->assignRole($admin->getId(), new DateTimeImmutable());

        $actor = $this->principal('MANAGE_USER_ROLES', 'ASSIGN_SUPER_ADMIN');
        $id = $target->getId()->toString();
        [, $assign] = $this->actions($target, $admin, $actor, AssignRoleToUser::class);
        $confirmed = $this->request('PUT', ['confirm' => true, 'confirm_super_admin' => true]);
        self::assertSame(200, $assign($confirmed, $id, $admin->getId()->toString())->getStatusCode());
    }

    /**
     * Confirms an authorized assignment to an unknown User does not dispatch a business write
     */
    public function testAssignmentToMissingUserReturnsNotFound(): void
    {
        [, $action] = $this->actions($this->target(), null, $this->principal('MANAGE_USER_ROLES'), null);
        $request = $this->request('PUT', ['confirm' => true]);
        $response = $action($request, UserId::generate()->toString(), RoleId::generate()->toString());
        self::assertSame(404, $response->getStatusCode());
    }

    /**
     * Builds the HTTP actions around a transaction double that verifies the released mutation boundary
     *
     * @phpstan-param class-string<Command>|null $expected
     *
     * @return array{Closure(Request, string): JsonResponse, Closure(Request, string, string): JsonResponse}
     */
    private function actions(
        User $target,
        ?Role $role,
        AuthenticatedUserPrincipal $actor,
        ?string $expected,
        string $operation = 'disable',
        bool $assigning = true
    ): array {
        $identity = new AccountIdentity($actor);
        $users = $this->createStub(UserRepository::class);
        $users->method('getById')->willReturnCallback(
            static fn(UserId $id): ?User => $target->getId()->equals($id) ? $target : null
        );
        $roles = $this->createStub(RoleRepository::class);
        $roles->method('getById')->willReturn($role);
        $connection = $this->createStub(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $locks = [];
        $connection->method('fetchOne')->willReturnCallback(static function (string $sql) use (&$locks): int {
            if (str_contains($sql, 'catalog_fences')) {
                $locks[] = 'catalog';
            }

            return 1;
        });
        $connection->method('executeQuery')->willReturnCallback(
            function (string $sql, array $params) use (&$locks): Result {
                self::assertMatchesRegularExpression(
                    '/^SELECT \w+\.id AS \w+ FROM \w+ \w+ WHERE \w+\.id = \? FOR UPDATE$/',
                    $sql
                );
                $id = $params[0];
                $locks[] = $id;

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
            $target,
            &$locks
        ): void {
            if ($command instanceof DisableUser || $command instanceof EnableUser || $command instanceof RestoreUser) {
                if (!$command->getUserId()->equals($target->getId())) {
                    throw new ResourceNotFound();
                }

                self::assertNotNull($expected);
                self::assertInstanceOf($expected, $command);
                self::assertSame([], $locks);

                return;
            }

            $guard->commitTransactional(static function () use ($command, $expected, $target, &$locks): void {
                self::assertNotNull($expected, 'A denied command must not reach the business mutation.');
                self::assertInstanceOf($expected, $command);
                self::assertSame(['catalog', $target->getId()->toString()], $locks);
            });
        });
        $administration = new UserAdministration(
            $connection,
            $guard,
            $bus,
            $this->userWriteLock($connection),
            new ManagedAccountPolicy($this->managedPolicy(), $roles),
            $users,
            $roles,
            $this->managedPolicy()->getRoles()[1]->getId()->toString()
        );
        $clock = $this->createStub(Clock::class);
        $transport = new CookieMutationAdmission(self::ORIGIN, str_repeat('a', 64));
        $attempts = new AccountAuthAttempts(new DbalAccountAuthAttempts($connection, $clock), str_repeat('b', 64));
        $responder = new AccountResponse(
            new AccountCookies(),
            $clock,
            new SafeHttpErrorPolicy(),
            $this->createStub(SafeHttpDiagnostics::class)
        );

        $input = AccountActionFixture::admission($transport, $attempts, $clock, $responder);
        $roleResponder = new ChangeUserRoleResponder($responder);
        $roleAction = match ($assigning) {
            true  => new AssignUserRoleAction($administration, $roleResponder),
            false => new RemoveUserRoleAction($administration, $roleResponder)
        };
        $change = new ChangeUserLifecycleResponder($responder);
        $lifecycle = match ($operation) {
            'enable' => new EnableUserAction($bus, $change),
            'restore' => new RestoreUserAction($bus, $change),
            default => new DisableUserAction($bus, $change)
        };

        return [
            static fn(Request $request, string $id): JsonResponse => AccountActionFixture::submitForIdentity(
                $input,
                $responder,
                $identity,
                $lifecycle->handle(...),
                $request,
                ...($operation === 'restore' ? [$request, $id, $identity] : [$id, $identity])
            ),
            static fn(
                Request $request,
                string $userId,
                string $roleId
            ): JsonResponse => AccountActionFixture::submitForIdentity(
                $input,
                $responder,
                $identity,
                $roleAction->handle(...),
                $request,
                ...($assigning ? [$request, $userId, $roleId, $identity] : [$userId, $roleId, $identity])
            )
        ];
    }

    /**
     * Supplies a deliberately incomplete Super Admin definition for fail-closed checks
     */
    private function adminRole(): Role
    {
        return Role::defineManaged(
            $this->managedPolicy()->getRoles()[1]->getId(),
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

<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Http\Account;

use App\Adapter\Http\Account\AccountCatalogQueries;
use App\Adapter\Http\Action\Api\V1\Permissions\ListPermissionsAction;
use App\Adapter\Http\Action\Api\V1\Permissions\ReadPermissionAction;
use App\Adapter\Http\Action\Api\V1\Roles\ListRolesAction;
use App\Adapter\Http\Action\Api\V1\Roles\Permissions\ReadRoleMembershipAction;
use App\Adapter\Http\Action\Api\V1\Roles\ReadRoleAction;
use App\Adapter\Http\Action\Api\V1\Users\ListUsersAction;
use App\Adapter\Http\Action\Api\V1\Users\ReadUserAction;
use App\Adapter\Http\Input\Account\CatalogPageInput;
use App\Adapter\Http\Responder\Api\V1\Permissions\ListPermissionsResponder;
use App\Adapter\Http\Responder\Api\V1\Permissions\ReadPermissionResponder;
use App\Adapter\Http\Responder\Api\V1\Roles\ListRolesResponder;
use App\Adapter\Http\Responder\Api\V1\Roles\Permissions\ReadRoleMembershipResponder;
use App\Adapter\Http\Responder\Api\V1\Roles\ReadRoleResponder;
use App\Adapter\Http\Responder\Api\V1\Users\ListUsersResponder;
use App\Adapter\Http\Responder\Api\V1\Users\ReadUserResponder;
use App\Adapter\Http\Response\AccountCatalogResponse;
use App\Adapter\Http\Response\AccountResponse;
use App\Adapter\Http\Security\Account\AccountCookies;
use App\Adapter\Http\Security\Account\CookieMutationAdmission;
use App\Adapter\Http\Security\Account\ProtectedAccountAccess;
use DateTimeImmutable;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\Authorization\PrincipalPermission;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionTier;
use Fight\AccessControl\Domain\AccessControl\Permission\Query\GetPermissionById;
use Fight\AccessControl\Domain\AccessControl\Permission\Query\ListPermissions;
use Fight\AccessControl\Domain\AccessControl\Permission\Query\PermissionView;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\Role\Query\GetRoleById;
use Fight\AccessControl\Domain\AccessControl\Role\Query\ListRoles;
use Fight\AccessControl\Domain\AccessControl\Role\Query\RoleView;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleName;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRevision;
use Fight\AccessControl\Domain\AccessControl\User\Query\GetUserById;
use Fight\AccessControl\Domain\AccessControl\User\Query\ListUsers;
use Fight\AccessControl\Domain\AccessControl\User\Query\UserView;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserState;
use Fight\Common\Adapter\Http\Error\SafeHttpDiagnostics;
use Fight\Common\Adapter\Http\Error\SafeHttpErrorPolicy;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Fight\Common\Domain\Collection\ArrayList;
use Fight\Common\Domain\Repository\ResultSet;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Exercises authorized package reads and the restricted shared-client projections
 */
#[CoversClass(AccountCatalogQueries::class)]
#[CoversClass(AccountCatalogResponse::class)]
#[CoversClass(AccountCookies::class)]
#[CoversClass(CookieMutationAdmission::class)]
#[CoversClass(CatalogPageInput::class)]
#[CoversClass(ListUsersAction::class)]
#[CoversClass(ListRolesAction::class)]
#[CoversClass(ListPermissionsAction::class)]
#[CoversClass(ProtectedAccountAccess::class)]
#[CoversClass(ReadUserAction::class)]
#[CoversClass(ReadRoleAction::class)]
#[CoversClass(ReadPermissionAction::class)]
#[CoversClass(ListUsersResponder::class)]
#[CoversClass(ListRolesResponder::class)]
#[CoversClass(ListPermissionsResponder::class)]
#[CoversClass(ReadUserResponder::class)]
#[CoversClass(ReadRoleResponder::class)]
#[CoversClass(ReadPermissionResponder::class)]
#[CoversClass(ReadRoleMembershipAction::class)]
#[CoversClass(ReadRoleMembershipResponder::class)]
#[CoversClass(AccountResponse::class)]
final class AccountCatalogTest extends TestCase
{
    private const string ORIGIN = 'https://catalog.example.test';

    /**
     * Keeps the full-directory total while rendering each referenced role without membership fields
     */
    public function testUserPageSharesRoleReadsAndDoesNotExposePrivateFields(): void
    {
        $a = $this->role('ROLE_ALPHA');
        $z = $this->role('ROLE_ZETA', true);
        $first = $this->user([$z->getRoleId(), $a->getRoleId()]);
        $second = $this->user([$a->getRoleId()]);
        $queries = $this->createMock(QueryBus::class);
        $queries->expects($this->exactly(3))->method('fetch')->willReturnCallback(
            static function (ListUsers|GetRoleById $query) use ($a, $z, $first, $second): ResultSet|RoleView {
                if ($query instanceof ListUsers) {
                    $paging = $query->getPagination();
                    self::assertSame(['created_at' => 'ASC'], $paging->orderings());
                    self::assertSame(2, $paging->offset());

                    $records = ArrayList::of(UserView::class);
                    $records->add($first);
                    $records->add($second);

                    return ResultSet::strict(2, 2, 5, $records);
                }

                return $query->getRoleId()->equals($a->getRoleId()) ? $a : $z;
            }
        );
        $response = $this->listAction($queries, 'READ_USERS')->handle(
            Request::create(self::ORIGIN.'?page=2&per_page=2')
        );
        $page = $this->data($response);
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertSame([2, 2, 3, 5], [
            $page['page'], $page['per_page'], $page['total_pages'], $page['total_records']
        ]);
        self::assertSame([
            'user_id'    => $first->getUserId()->toString(),
            'email'      => 'account@example.test',
            'state'      => 'active',
            'roles'      => [['name' => 'ROLE_ALPHA', 'managed' => false], ['name' => 'ROLE_ZETA', 'managed' => true]],
            'created_at' => '2026-04-01T11:00:00+00:00',
            'updated_at' => '2026-04-01T11:00:00+00:00'
        ], $page['records'][0]);
        self::assertSame([['name' => 'ROLE_ALPHA', 'managed' => false]], $page['records'][1]['roles']);
    }

    /**
     * Maps explicit catalog ordering before lookup, including an empty page with a nonzero total
     */
    #[DataProvider('catalogPages')]
    public function testEmptyPageKeepsAuthorizedTotal(string $catalog, string $sort, string $column): void
    {
        $queries = $this->createMock(QueryBus::class);
        $queries->expects($this->once())->method('fetch')->willReturnCallback(
            static function (ListRoles|ListPermissions $query) use ($column): ResultSet {
                self::assertSame([$column => 'DESC'], $query->getPagination()->orderings());
                $class = $query instanceof ListRoles ? RoleView::class : PermissionView::class;

                return ResultSet::strict(1000, 1, 5, ArrayList::of($class));
            }
        );
        $response = $this->listAction($queries, 'READ_'.strtoupper($catalog), $catalog)->handle(
            Request::create(self::ORIGIN.'?page=1000&per_page=1&sort='.$sort.'&order=desc')
        );
        self::assertSame(
            ['page' => 1000, 'per_page' => 1, 'total_pages' => 5, 'total_records' => 5, 'records' => []],
            $this->data($response)
        );
        $invalid = Request::create(self::ORIGIN.'?page=0');
        $action = $this->listAction($queries, 'READ_'.strtoupper($catalog), $catalog);
        self::assertSame(400, $action->handle($invalid)->getStatusCode());
    }

    /**
     * Supplies the allowed Role and Permission sorts
     *
     * @return iterable<list<string>>
     */
    public static function catalogPages(): iterable
    {
        yield ['roles', 'Name', 'name'];
        yield ['permissions', 'ID', 'id'];
    }

    /**
     * Rejects unsupported and ambiguous query selectors before dispatch
     */
    #[DataProvider('invalidParameters')]
    public function testInvalidParametersDoNotReachTheBus(string $query): void
    {
        $bus = $this->createMock(QueryBus::class);
        $bus->expects($this->never())->method('fetch');
        $action = $this->listAction($bus, 'READ_USERS');

        self::assertSame(400, $action->handle(Request::create(self::ORIGIN.'?'.$query))->getStatusCode());
    }

    /**
     * Supplies bounds, unsupported sorts, duplicates and a search attempt
     *
     * @return iterable<list<string>>
     */
    public static function invalidParameters(): iterable
    {
        yield ['page=-1'];
        yield ['page=1001'];
        yield ['per_page=0'];
        yield ['per_page=101'];
        yield ['page=1&page=2'];
        yield ['search=example'];
        yield ['page[]=2'];
        yield ['sort=Name'];
        yield ['sort=created_at'];
        yield ['order=ASC'];
        yield ['page='.str_repeat('1', 256)];
    }

    /**
     * Checks safe detail fields and hides existence without the corresponding read right
     */
    public function testDetailRequiresItsOwnPermissionAndPreservesAuthorizedNotFound(): void
    {
        $role = $this->role('ROLE_SAMPLE');
        $permission = new PermissionView(
            PermissionId::generate(),
            PermissionName::fromString('READ_USERS'),
            PermissionTier::ADMIN_SAFE,
            true
        );
        $bus = $this->createMock(QueryBus::class);
        $bus->expects($this->exactly(3))->method('fetch')->willReturnCallback(
            static function (GetRoleById|GetUserById|GetPermissionById $query) use (
                $role,
                $permission
            ): RoleView|PermissionView {
                if ($query instanceof GetRoleById) {
                    self::assertTrue($role->getRoleId()->equals($query->getRoleId()));

                    return $role;
                }

                if ($query instanceof GetPermissionById) {
                    self::assertTrue($permission->getPermissionId()->equals($query->getPermissionId()));

                    return $permission;
                }

                throw new ResourceNotFound();
            }
        );
        $path = Request::create(self::ORIGIN);
        $id = $role->getRoleId()->toString();
        $denied = $this->detailAction($bus, 'READ_USERS', 'roles')->handle($path, $id);
        self::assertSame(403, $denied->getStatusCode());
        $data = $this->data($this->detailAction($bus, 'READ_ROLES', 'roles')->handle($path, $id));
        self::assertSame([
            'role_id'  => $id,
            'name'     => 'ROLE_SAMPLE',
            'managed'  => false,
            'revision' => $role->getRevision()->toString()
        ], $data);
        self::assertSame(404, $this->detailAction($bus, 'READ_USERS')->handle($path, $id)->getStatusCode());
        $permissions = $this->detailAction($bus, 'READ_PERMISSIONS', 'permissions');
        self::assertSame(400, $permissions->handle($path, 'wrong')->getStatusCode());
        $permissionId = $permission->getPermissionId()->toString();
        self::assertSame([
            'permission_id' => $permissionId,
            'name'          => 'READ_USERS',
            'tier'          => PermissionTier::ADMIN_SAFE->value,
            'managed'       => true
        ], $this->data($permissions->handle($path, $permissionId)));
    }

    /**
     * Requires both rights on one snapshot and shows actual assigned Permission definitions
     */
    public function testMembershipUsesBothRightsAndDoesNotBroadenToTheCatalog(): void
    {
        $permission = new PermissionView(
            PermissionId::generate(),
            PermissionName::fromString('READ_USERS'),
            PermissionTier::ADMIN_SAFE,
            true
        );
        $role = $this->role('ROLE_SAMPLE', permissions: [$permission->getPermissionId()]);
        $bus = $this->createMock(QueryBus::class);
        $bus->expects($this->exactly(2))->method('fetch')->willReturnCallback(
            static function (GetRoleById|GetPermissionById $query) use ($role, $permission): RoleView|PermissionView {
                if ($query instanceof GetRoleById) {
                    return $role;
                }

                self::assertTrue($query->getPermissionId()->equals($permission->getPermissionId()));

                return $permission;
            }
        );
        $path = Request::create(self::ORIGIN);
        $id = $role->getRoleId()->toString();
        $denied = $this->membershipAction($bus, 'READ_ROLES')->handle($path, $id);
        self::assertSame(403, $denied->getStatusCode());
        $allowed = $this->membershipAction($bus, 'READ_ROLES', 'READ_PERMISSIONS')->handle($path, $id);
        self::assertSame([
            'role_id'     => $id,
            'revision'    => $role->getRevision()->toString(),
            'permissions' => [[
                'permission_id' => $permission->getPermissionId()->toString(),
                'name'          => 'READ_USERS',
                'tier'          => PermissionTier::ADMIN_SAFE->value,
                'managed'       => true
            ]]
        ], $this->data($allowed));
    }

    /**
     * Fails closed when a User role lookup is missing, mismatched, or inconsistently named
     */
    #[DataProvider('brokenReferences')]
    public function testUserReadsFailClosedOnBrokenRoles(string $failure): void
    {
        $first = $this->role('ROLE_SAMPLE');
        $second = $this->role('ROLE_SAMPLE');
        $user = $this->user([$first->getRoleId(), $second->getRoleId()]);
        $bus = $this->createStub(QueryBus::class);
        $bus->method('fetch')->willReturnCallback(static function (GetUserById|GetRoleById $query) use (
            $user,
            $first,
            $second,
            $failure
        ): UserView|RoleView {
            if ($query instanceof GetUserById) {
                return $user;
            }

            if ($query->getRoleId()->equals($first->getRoleId())) {
                return $first;
            }

            return match ($failure) {
                'missing'    => throw new ResourceNotFound('private role details'),
                'mismatched' => $first,
                default      => $second
            };
        });
        $response = $this->detailAction($bus, 'READ_USERS')->handle(
            Request::create(self::ORIGIN),
            $user->getUserId()->toString()
        );
        self::assertSame(500, $response->getStatusCode());
        self::assertStringNotContainsString('ROLE_SAMPLE', (string) $response->getContent());
    }

    /**
     * Shows the safe detail after resolving one selected User
     */
    public function testUserDetailShowsOnlyTheSelectedUser(): void
    {
        $user = $this->user([]);
        $bus = $this->createMock(QueryBus::class);
        $bus->expects($this->once())->method('fetch')->with($this->isInstanceOf(GetUserById::class))->willReturn($user);
        $action = $this->detailAction($bus, 'READ_USERS');
        $result = $action->handle(Request::create(self::ORIGIN), $user->getUserId()->toString());

        self::assertSame(200, $result->getStatusCode());
        self::assertSame($user->getUserId()->toString(), $this->data($result)['user_id']);
    }

    /**
     * Supplies inconsistent Role query results
     *
     * @return iterable<list<string>>
     */
    public static function brokenReferences(): iterable
    {
        yield ['missing'];
        yield ['mismatched'];
        yield ['duplicate'];
    }

    /**
     * Rejects a permission definition with the wrong identity rather than publishing it
     */
    public function testMismatchedAssignedPermissionFailsClosed(): void
    {
        $role = $this->role('ROLE_SAMPLE', permissions: [PermissionId::generate()]);
        $bus = $this->createStub(QueryBus::class);
        $bus->method('fetch')->willReturn($role, $role);
        $response = $this->membershipAction($bus, 'READ_ROLES', 'READ_PERMISSIONS')->handle(
            Request::create(self::ORIGIN),
            $role->getRoleId()->toString()
        );
        self::assertSame(500, $response->getStatusCode());
    }

    /**
     * Builds the list interaction with the supplied bus and grants
     */
    private function listAction(
        QueryBus $bus,
        string $grant,
        string $catalog = 'users'
    ): ListUsersAction|ListRolesAction|ListPermissionsAction {
        $transport = $this->transport();
        $access = $this->access($grant);
        $format = new AccountCatalogResponse();
        $failures = $this->failures();

        return match ($catalog) {
            'roles' => new ListRolesAction($transport, $access, $bus, new ListRolesResponder($format, $failures)),
            'permissions' => new ListPermissionsAction(
                $transport,
                $access, $bus, new ListPermissionsResponder($format, $failures)
            ),
            default => new ListUsersAction(
                $transport,
                $access,
                $bus,
                new AccountCatalogQueries($bus),
                new ListUsersResponder($format, $failures)
            )
        };
    }

    /**
     * Builds the detail interaction with the supplied bus and grants
     */
    private function detailAction(
        QueryBus $bus,
        string $grant,
        string $catalog = 'users'
    ): ReadUserAction|ReadRoleAction|ReadPermissionAction {
        $transport = $this->transport();
        $access = $this->access($grant);
        $format = new AccountCatalogResponse();
        $failures = $this->failures();

        return match ($catalog) {
            'roles' => new ReadRoleAction($transport, $access, $bus, new ReadRoleResponder($format, $failures)),
            'permissions' => new ReadPermissionAction(
                $transport,
                $access, $bus, new ReadPermissionResponder($format, $failures)
            ),
            default => new ReadUserAction(
                $transport,
                $access,
                $bus,
                new AccountCatalogQueries($bus),
                new ReadUserResponder($format, $failures)
            )
        };
    }

    /**
     * Builds the membership interaction with the supplied bus and grants
     */
    private function membershipAction(QueryBus $bus, string ...$grants): ReadRoleMembershipAction
    {
        return new ReadRoleMembershipAction(
            $this->transport(),
            $this->access(...$grants),
            $bus,
            new AccountCatalogQueries($bus),
            new ReadRoleMembershipResponder(new AccountCatalogResponse(), $this->failures())
        );
    }

    /**
     * Builds one in-memory principal with only the stated grants
     */
    private function access(string ...$names): ProtectedAccountAccess
    {
        $principal = new AuthenticatedUserPrincipal(UserId::generate(), RefreshSessionId::generate(), 1, [], array_map(
            static fn(string $name): PrincipalPermission => new PrincipalPermission(
                PermissionId::generate(),
                PermissionName::fromString($name)
            ),
            $names
        ));

        return new ProtectedAccountAccess(static fn(): AuthenticatedUserPrincipal => $principal);
    }

    /**
     * Builds an exact-origin guard without consulting real runtime keys
     */
    private function transport(): CookieMutationAdmission
    {
        return new CookieMutationAdmission(self::ORIGIN, str_repeat('a', 64));
    }

    /**
     * Builds the safe account error response mapping
     */
    private function failures(): AccountResponse
    {
        return new AccountResponse(
            new AccountCookies(),
            $this->createStub(Clock::class),
            new SafeHttpErrorPolicy(),
            $this->createStub(SafeHttpDiagnostics::class)
        );
    }

    /**
     * Builds a Role with only the given member IDs
     *
     * @phpstan-param list<PermissionId> $permissions
     */
    private function role(string $name, bool $managed = false, array $permissions = []): RoleView
    {
        return new RoleView(
            RoleId::generate(),
            RoleName::fromString($name),
            $managed,
            $permissions,
            RoleRevision::initial()
        );
    }

    /**
     * Builds a safe User view with the specified Role references
     *
     * @phpstan-param list<RoleId> $roles
     */
    private function user(array $roles): UserView
    {
        $time = new DateTimeImmutable('2026-04-01T13:00:00+02:00');

        $email = EmailAddress::fromString('Account@EXAMPLE.test');

        return new UserView(UserId::generate(), $email, UserState::ACTIVE, $roles, $time, $time);
    }

    /**
     * Reads the confirmed safe JSend data
     *
     * @return array<string, mixed>
     */
    private function data(JsonResponse $response): array
    {
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        /** @var array{status: string, data: array<string, mixed>} $envelope */
        $envelope = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('success', $envelope['status']);

        return $envelope['data'];
    }
}

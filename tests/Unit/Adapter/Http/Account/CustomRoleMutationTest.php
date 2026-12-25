<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Http\Account;

use App\Adapter\Http\Account\AccountAdministrationCommit;
use App\Adapter\Http\Account\AccountCatalogQueries;
use App\Adapter\Http\Account\RoleMutationFailure;
use App\Adapter\Http\Action\Api\Role\CreateCustomRoleAction;
use App\Adapter\Http\Action\Api\Role\GrantCustomRolePermissionAction;
use App\Adapter\Http\Action\Api\Role\RemoveCustomRoleAction;
use App\Adapter\Http\Action\Api\Role\RenameCustomRoleAction;
use App\Adapter\Http\Action\Api\Role\RevokeCustomRolePermissionAction;
use App\Adapter\Http\Input\Account\AccountAuthInput;
use App\Adapter\Http\Input\Account\CustomRoleInput;
use App\Adapter\Http\Responder\Api\Role\CreateCustomRoleResponder;
use App\Adapter\Http\Responder\Api\Role\GrantCustomRolePermissionResponder;
use App\Adapter\Http\Responder\Api\Role\RemoveCustomRoleResponder;
use App\Adapter\Http\Responder\Api\Role\RenameCustomRoleResponder;
use App\Adapter\Http\Responder\Api\Role\RevokeCustomRolePermissionResponder;
use App\Adapter\Http\Response\AccountCatalogResponse;
use App\Adapter\Http\Response\AccountResponse;
use App\Adapter\Http\Security\Account\AccountAuthAttempts;
use App\Adapter\Http\Security\Account\AccountCookies;
use App\Adapter\Http\Security\Account\CookieMutationAdmission;
use App\Adapter\Http\Security\Account\ProtectedAccountAccess;
use App\Adapter\Persistence\Access\DbalAccountAuthAttempts;
use App\Adapter\Persistence\Access\GuardedAccountCommit;
use App\Adapter\Persistence\Repository\Access\DoctrineRefreshSessionRepository;
use App\Adapter\Persistence\Repository\Access\DoctrineUserRepository;
use App\Adapter\Persistence\Repository\BaseRepository;
use App\Tests\Unit\Adapter\Persistence\Access\MappedAccountRows;
use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\Authorization\PrincipalPermission;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\Role\Command\CreateCustomRole;
use Fight\AccessControl\Domain\AccessControl\Role\Command\GrantPermissionToCustomRole;
use Fight\AccessControl\Domain\AccessControl\Role\Command\RemoveCustomRole;
use Fight\AccessControl\Domain\AccessControl\Role\Command\RenameCustomRole;
use Fight\AccessControl\Domain\AccessControl\Role\Command\RevokePermissionFromCustomRole;
use Fight\AccessControl\Domain\AccessControl\Role\Exception\RoleConflictException;
use Fight\AccessControl\Domain\AccessControl\Role\Query\GetRoleById;
use Fight\AccessControl\Domain\AccessControl\Role\Query\RoleView;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleName;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRevision;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Adapter\Http\Error\SafeHttpDiagnostics;
use Fight\Common\Adapter\Http\Error\SafeHttpErrorPolicy;
use Fight\Common\Application\Error\Exception\PreconditionFailed;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\Error\Exception\RuleViolation;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Fight\Common\Application\Repository\TransactionalUnitOfWork;
use Fight\Common\Domain\Messaging\Command\Command;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Throwable;

/**
 * Class CustomRoleMutationTest
 *
 * @phpstan-type RoleCommand CreateCustomRole|RenameCustomRole|RemoveCustomRole|GrantPermissionToCustomRole|RevokePermissionFromCustomRole
 */
#[CoversClass(CreateCustomRoleAction::class)]
#[CoversClass(RenameCustomRoleAction::class)]
#[CoversClass(RemoveCustomRoleAction::class)]
#[CoversClass(GrantCustomRolePermissionAction::class)]
#[CoversClass(RevokeCustomRolePermissionAction::class)]
#[CoversClass(CreateCustomRoleResponder::class)]
#[CoversClass(RenameCustomRoleResponder::class)]
#[CoversClass(RemoveCustomRoleResponder::class)]
#[CoversClass(GrantCustomRolePermissionResponder::class)]
#[CoversClass(RevokeCustomRolePermissionResponder::class)]
#[CoversClass(AccountCatalogResponse::class)]
#[CoversClass(RoleMutationFailure::class)]
#[CoversClass(AccountCatalogQueries::class)]
#[CoversClass(CustomRoleInput::class)]
#[CoversClass(AccountAdministrationCommit::class)]
#[CoversClass(BaseRepository::class)]
#[CoversClass(DoctrineUserRepository::class)]
#[CoversClass(DoctrineRefreshSessionRepository::class)]
final class CustomRoleMutationTest extends TestCase
{
    use MappedAccountRows;

    private const string ORIGIN = 'https://symfony-role-unit.example.test';

    private const string REVISION = '61cb9549-f18a-4a3e-8ea7-799c1ae52f72:1';

    private const string NEXT_REVISION = '61cb9549-f18a-4a3e-8ea7-799c1ae52f72:2';

    private const string ROLE = '5acc39b0-1066-4d67-b6e1-45b628c2222e';

    private const string PERMISSION = 'ff4975e9-328d-4339-a044-8b92a87b14d0';

    /**
     * Exercises each exact admitted intent and verifies the released command and wire result
     *
     * @phpstan-param array<string, mixed> $body
     * @phpstan-param class-string<Command> $type
     * @phpstan-param array<string, mixed>|null $data
     */
    #[DataProvider('intents')]
    public function testEachOperationUsesItsOwnAdmissionAndPackageCommand(
        string $operation,
        string $method,
        string $permission,
        array $body,
        string $type,
        int $status,
        ?array $data,
        bool $hasPermission = false
    ): void {
        $actor = self::actor($permission);
        $bus = $this->createMock(CommandBus::class);
        $queries = $this->createMock(QueryBus::class);
        $isPermissionMutation = in_array($operation, ['grant', 'revoke'], true);
        $view = self::role(revision: $isPermissionMutation ? self::REVISION : null, hasPermission: $hasPermission);
        $id = null;
        $observe = static function (Command $command) use (&$id, $actor, $type, $body): void {
            self::assertInstanceOf($type, $command);
            /** @var RoleCommand $command */
            self::assertTrue($command->getActorId()->equals($actor->getUserId()));
            $id = $command->getRoleId()->toString();
            if (!$command instanceof CreateCustomRole) {
                self::assertSame(self::ROLE, $id);
            }

            if ($command instanceof CreateCustomRole || $command instanceof RenameCustomRole) {
                self::assertSame($body['name'], $command->getName()->toString());
            }

            if ($command instanceof RenameCustomRole || $command instanceof RemoveCustomRole) {
                self::assertSame(self::REVISION, $command->getExpectedRevision()->toString());
            }

            if ($command instanceof GrantPermissionToCustomRole || $command instanceof RevokePermissionFromCustomRole) {
                self::assertSame(self::PERMISSION, $command->getPermissionId()->toString());
                self::assertSame($body['expected_revision'], $command->getExpectedRevision()->toString());
            }
        };
        $action = $this->action(static fn(): AuthenticatedUserPrincipal => $actor, $bus, $queries, $observe);
        if ($operation === 'rename' || $isPermissionMutation) {
            $queries->expects($this->once())->method('fetch')->with(new GetRoleById($view->getRoleId()))
                ->willReturn($view);
        } else {
            $queries->expects($this->never())->method('fetch');
        }

        if ($operation === 'rename') {
            self::assertNotNull($data);
            $data['revision'] = $view->getRevision()->toString();
        }

        $response = $action(self::request($method, $body), $operation, self::ROLE, self::PERMISSION);
        if ($operation === 'create') {
            self::assertIsString($id);
            self::assertNotSame(self::ROLE, $id);
            $data = ['role_id' => ProtectedAccountAccess::canonicalId($id)];
        }

        self::assertSame($status, $response->getStatusCode());
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertSame(['status' => 'success', 'data' => $data], json_decode((string) $response->getContent(), true));
    }

    /**
     * Gives the wire intents independently of the production definitions
     *
     * @return iterable<array{string, string, string, array<string, mixed>, class-string<Command>, int,
     *     array<string, mixed>|null, 7?: bool}>
     */
    public static function intents(): iterable
    {
        yield ['create', 'POST', 'CREATE_ROLES', ['name' => 'ROLE_NEW'], CreateCustomRole::class, 201, null];
        yield ['rename', 'PATCH', 'UPDATE_ROLES', ['name' => 'ROLE_NEW', 'expected_revision' => self::REVISION],
            RenameCustomRole::class, 200, ['role_id' => self::ROLE, 'name' => 'ROLE_NEW', 'managed' => false]];
        yield ['remove', 'DELETE', 'DELETE_ROLES', ['expected_revision' => self::REVISION, 'confirm' => true],
            RemoveCustomRole::class, 200, null];
        $confirmed = ['confirm' => true, 'expected_revision' => self::REVISION];
        yield ['grant', 'PUT', 'MANAGE_ROLE_PERMISSIONS', $confirmed,
            GrantPermissionToCustomRole::class, 200, ['revision' => self::NEXT_REVISION]];
        yield ['grant', 'PUT', 'MANAGE_ROLE_PERMISSIONS', $confirmed,
            GrantPermissionToCustomRole::class, 200, ['revision' => self::REVISION], true];
        yield ['revoke', 'DELETE', 'MANAGE_ROLE_PERMISSIONS', $confirmed,
            RevokePermissionFromCustomRole::class, 200, ['revision' => self::NEXT_REVISION], true];
        yield ['revoke', 'DELETE', 'MANAGE_ROLE_PERMISSIONS', $confirmed,
            RevokePermissionFromCustomRole::class, 200, ['revision' => self::REVISION]];
    }

    /**
     * Invalid intent must never reach the command bus, even with every Role mutation permission
     *
     * @phpstan-param array<string, mixed> $body
     */
    #[DataProvider('invalidIntents')]
    public function testRejectsInvalidIntent(
        string $operation,
        string $method,
        array $body,
        string $id,
        ?string $permission = null
    ): void {
        $actor = self::actor('CREATE_ROLES', 'UPDATE_ROLES', 'DELETE_ROLES', 'MANAGE_ROLE_PERMISSIONS');
        $bus = $this->createMock(CommandBus::class);
        $queries = $this->createMock(QueryBus::class);
        $queries->expects($this->never())->method('fetch');
        $action = $this->action(static fn(): AuthenticatedUserPrincipal => $actor, $bus, $queries);

        self::assertSame(400, $action(self::request($method, $body), $operation, $id, $permission)->getStatusCode());
    }

    /**
     * Supplies ambiguous or malformed body fields and malformed target identities
     *
     * @return iterable<array{string, string, array<string, mixed>, string, 4?: string}>
     */
    public static function invalidIntents(): iterable
    {
        yield ['create', 'POST', [], ''];
        yield ['create', 'POST', ['role_id' => self::ROLE], ''];
        yield ['create', 'POST', ['name' => 'ROLE_NEW', 'permissions' => []], ''];
        yield ['create', 'POST', ['name' => true], ''];
        yield ['create', 'POST', ['name' => 'ROLE_'.str_repeat('A', 251)], ''];
        yield ['create', 'POST', ['name' => 'role_bad'], ''];
        yield ['rename', 'PATCH', ['name' => 'ROLE_NEW', 'expected_revision' => 'invalid'], self::ROLE];
        yield ['remove', 'DELETE', ['expected_revision' => self::REVISION, 'confirm' => 1], self::ROLE];
        yield ['remove', 'DELETE', ['expected_revision' => self::REVISION, 'confirm' => true], 'invalid'];
        yield ['grant', 'PUT', ['confirm' => true], self::ROLE, self::PERMISSION];
        yield [
            'grant', 'PUT', ['confirm' => false, 'expected_revision' => self::REVISION], self::ROLE, self::PERMISSION
        ];
        yield ['grant', 'PUT', ['confirm' => true, 'expected_revision' => self::REVISION], self::ROLE];
        yield ['revoke', 'DELETE', ['confirm' => false, 'expected_revision' => self::REVISION], self::ROLE];
        yield ['revoke', 'DELETE', ['confirm' => true, 'expected_revision' => 123], self::ROLE, self::PERMISSION];
        yield ['rename', 'PATCH', ['expected_revision' => self::REVISION], self::ROLE];
    }

    /**
     * Read authority is not enough, and an initially admitted actor must still hold the exact mutation permission
     */
    public function testPermissionIsIndependentAndRecheckedInsideTransaction(): void
    {
        $authorized = self::actor('DELETE_ROLES');
        $limited = new AuthenticatedUserPrincipal(
            $authorized->getUserId(),
            $authorized->getRefreshSessionId(),
            1,
            [],
            []
        );
        $bus = $this->createMock(CommandBus::class);
        $queries = $this->createMock(QueryBus::class);
        $queries->expects($this->never())->method('fetch');
        $operationReached = static fn() => self::fail('Lost authority must stop before the package mutation.');
        $reads = 0;
        $action = $this->action(static function () use ($authorized, $limited, &$reads): AuthenticatedUserPrincipal {
            return ++$reads === 1 ? $authorized : $limited;
        }, $bus, $queries, $operationReached);
        $body = ['expected_revision' => self::REVISION, 'confirm' => true];
        $request = self::request('DELETE', $body);
        self::assertSame(403, $action($request, 'remove', self::ROLE, null)->getStatusCode());
        self::assertSame(2, $reads);
        $readOnly = self::actor('READ_ROLES');
        $action = $this->action(
            static fn(): AuthenticatedUserPrincipal => $readOnly,
            $this->createMock(CommandBus::class),
            $queries
        );
        self::assertSame(403, $action($request, 'remove', self::ROLE, null)->getStatusCode());
    }

    /**
     * Neither stale revisions nor later conflicts return diagnostics or retry automatically
     */
    #[DataProvider('failures')]
    public function testErrorsAreSafeAndNeverReplay(Throwable $failure, int $status): void
    {
        $actor = self::actor('UPDATE_ROLES');
        $bus = $this->createMock(CommandBus::class);
        $queries = $this->createMock(QueryBus::class);
        $queries->expects($this->never())->method('fetch');
        $reject = static fn() => throw $failure;
        $action = $this->action(static fn(): AuthenticatedUserPrincipal => $actor, $bus, $queries, $reject);
        $request = self::request('PATCH', ['name' => 'ROLE_NEW', 'expected_revision' => self::REVISION]);
        $response = $action($request, 'rename', self::ROLE, null);
        self::assertSame($status, $response->getStatusCode());
        self::assertStringNotContainsString('private', (string) $response->getContent());
        if ($status === 409) {
            self::assertSame('{"status":"fail","data":{"message":"State conflict."}}', $response->getContent());
        }
    }

    /**
     * Distinguishes known Role conflicts from unrelated failures
     *
     * @return iterable<array{Throwable, int}>
     */
    public static function failures(): iterable
    {
        yield [new PreconditionFailed('private stale', previous: new RoleConflictException()), 409];
        yield [new StateConflict('private later conflict'), 409];
        yield [new RoleConflictException(), 409];
        yield [new RuleViolation('private ineligible target'), 409];
        yield [new PreconditionFailed('private other precondition'), 412];
        yield [new ResourceNotFound('private target'), 404];
    }

    /**
     * Rejects permission mutation when the current Role cannot be verified
     */
    public function testPermissionMutationRequiresTheExactRole(): void
    {
        $actor = self::actor('MANAGE_ROLE_PERMISSIONS');
        $queries = $this->createMock(QueryBus::class);
        $queries->expects($this->exactly(2))->method('fetch')
            ->willReturnCallback(static function (GetRoleById $query): RoleView {
                if ($query->getRoleId()->toString() === self::ROLE) {
                    throw new ResourceNotFound('private target');
                }

                return self::role();
            });
        $action = $this->action(
            static fn(): AuthenticatedUserPrincipal => $actor,
            $this->createMock(CommandBus::class),
            $queries
        );
        $request = self::request('PUT', ['confirm' => true, 'expected_revision' => self::REVISION]);
        self::assertSame(404, $action($request, 'grant', self::ROLE, self::PERMISSION)->getStatusCode());
        $unrelated = $action($request, 'grant', RoleId::generate()->toString(), self::PERMISSION);
        self::assertSame(500, $unrelated->getStatusCode());
    }

    /**
     * A stale view or interrupted dispatch cannot report the request's settled revision
     */
    public function testPermissionMutationDoesNotReportAnUnsettledRevision(): void
    {
        $actor = self::actor('MANAGE_ROLE_PERMISSIONS');
        $queries = $this->createMock(QueryBus::class);
        $role = RoleId::fromString(self::ROLE);
        $queries->expects($this->exactly(2))->method('fetch')->with(new GetRoleById($role))->willReturn(
            self::role(revision: self::NEXT_REVISION),
            self::role(revision: self::REVISION)
        );
        $bus = $this->createMock(CommandBus::class);
        $action = $this->action(
            static fn(): AuthenticatedUserPrincipal => $actor,
            $bus,
            $queries,
            static fn() => throw new RuntimeException('private dispatch failure')
        );
        $body = ['confirm' => true, 'expected_revision' => self::REVISION];
        $stale = $action(self::request('PUT', $body), 'grant', self::ROLE, self::PERMISSION);
        self::assertSame(409, $stale->getStatusCode());
        $interrupted = $action(self::request('DELETE', $body), 'revoke', self::ROLE, self::PERMISSION);
        self::assertSame(500, $interrupted->getStatusCode());
        self::assertStringNotContainsString(self::REVISION, (string) $interrupted->getContent());
        self::assertStringNotContainsString('private', (string) $interrupted->getContent());
    }

    /**
     * An absent or unrelated post-commit read must not claim an authoritative rename result
     */
    public function testRenameRequiresAnExactPostCommitResult(): void
    {
        $actor = self::actor('UPDATE_ROLES');
        foreach ([true, false] as $missing) {
            $bus = $this->createMock(CommandBus::class);
            $queries = $this->createMock(QueryBus::class);
            $fetch = $queries->expects($this->once())->method('fetch');
            if ($missing) {
                $fetch->willThrowException(new ResourceNotFound('private result'));
            } else {
                $fetch->willReturn(self::role(RoleId::generate()));
            }

            $committed = static function (): void {
            };
            $action = $this->action(static fn(): AuthenticatedUserPrincipal => $actor, $bus, $queries, $committed);
            $request = self::request('PATCH', ['name' => 'ROLE_NEW', 'expected_revision' => self::REVISION]);
            self::assertSame(500, $action($request, 'rename', self::ROLE, null)->getStatusCode());
        }
    }

    /**
     * Builds the real entry and transaction fence around one observable package dispatch
     *
     * @phpstan-param Closure(): AuthenticatedUserPrincipal $principal
     * @phpstan-param CommandBus&MockObject $bus
     * @phpstan-param (Closure(RoleCommand): void)|null $operation
     *
     * @return Closure(Request, string, ?string, ?string): JsonResponse
     */
    private function action(
        Closure $principal,
        CommandBus $bus,
        QueryBus $queries,
        ?Closure $operation = null
    ): Closure {
        $access = new ProtectedAccountAccess($principal);
        $db = $this->createStub(Connection::class);
        $db->method('isTransactionActive')->willReturn(true);
        $db->method('fetchOne')->willReturn(1);
        $work = $this->createStub(TransactionalUnitOfWork::class);
        $work->method('commitTransactional')->willReturnCallback(static fn(callable $run): mixed => $run());
        $commit = new GuardedAccountCommit($work);
        if ($operation === null) {
            $bus->expects($this->never())->method('execute');
        } else {
            $bus->expects($this->once())->method('execute')->willReturnCallback(static function (Command $command) use (
                $commit,
                $operation
            ): void {
                /** @var RoleCommand $command */
                $commit->commitTransactional(static fn() => $operation($command));
            });
        }

        $clock = $this->createStub(Clock::class);
        $input = new AccountAuthInput(
            new CookieMutationAdmission(self::ORIGIN, str_repeat('a', 64)),
            new AccountAuthAttempts(new DbalAccountAuthAttempts($db, $clock), str_repeat('b', 64)),
            $clock
        );

        [$lockUser, $lockSession] = $this->mappedIdLocks($db);
        $guarded = new AccountAdministrationCommit($db, $lockUser, $lockSession, $access, $commit, $bus);
        $catalog = new AccountCatalogResponse();
        $responses = new AccountResponse(
            new AccountCookies(),
            $clock,
            new SafeHttpErrorPolicy(),
            $this->createStub(SafeHttpDiagnostics::class)
        );

        return static fn(
            Request $request,
            string $route,
            ?string $role,
            ?string $permission
        ): JsonResponse => match ($route) {
            'create' => new CreateCustomRoleAction(
                $access,
                $input, $guarded, new CreateCustomRoleResponder($catalog, $responses)
            )->handle($request),
            'rename' => new RenameCustomRoleAction(
                $access,
                $input, $guarded, $queries, new RenameCustomRoleResponder($catalog, $responses)
            )->handle($request, (string) $role),
            'remove' => new RemoveCustomRoleAction(
                $access,
                $input, $guarded, new RemoveCustomRoleResponder($responses)
            )->handle($request, (string) $role),
            'grant' => new GrantCustomRolePermissionAction(
                $access,
                $input,
                $guarded,
                new AccountCatalogQueries($queries),
                new GrantCustomRolePermissionResponder($responses)
            )->handle($request, (string) $role, (string) $permission),
            'revoke' => new RevokeCustomRolePermissionAction(
                $access,
                $input,
                $guarded,
                new AccountCatalogQueries($queries),
                new RevokeCustomRolePermissionResponder($responses)
            )->handle($request, (string) $role, (string) $permission),
            default => throw new LogicException('Unknown Role operation in test')
        };
    }

    /**
     * Makes a current principal without granting other operations or catalog reads
     */
    private static function actor(string ...$permissions): AuthenticatedUserPrincipal
    {
        $authority = array_map(static fn(string $name): PrincipalPermission => new PrincipalPermission(
            PermissionId::generate(),
            PermissionName::fromString($name)
        ), $permissions);

        return new AuthenticatedUserPrincipal(UserId::generate(), RefreshSessionId::generate(), 1, [], $authority);
    }

    /**
     * Builds a current state distinct from the caller's displayed revision
     */
    private static function role(?RoleId $id = null, ?string $revision = null, bool $hasPermission = false): RoleView
    {
        $at = new DateTimeImmutable();

        return RoleView::fromRole(Role::reconstitute(
            $id ?? RoleId::fromString(self::ROLE),
            RoleName::fromString('ROLE_NEW'),
            $hasPermission ? [PermissionId::fromString(self::PERMISSION)] : [],
            false,
            $at,
            $at,
            $revision === null ? RoleRevision::initial() : RoleRevision::fromString($revision)
        ));
    }

    /**
     * Makes a same-origin synthetic body
     *
     * @phpstan-param array<string, mixed> $body
     */
    private static function request(string $method, array $body): Request
    {
        return Request::create(self::ORIGIN, $method, server: [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ORIGIN' => self::ORIGIN
        ], content: json_encode((object) $body, JSON_THROW_ON_ERROR));
    }
}

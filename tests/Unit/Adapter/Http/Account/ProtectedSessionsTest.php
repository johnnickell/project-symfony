<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Http\Account;

use App\Adapter\Http\Account\AccountAdministrationCommit;
use App\Adapter\Http\Account\CurrentSessionConflict;
use App\Adapter\Http\Account\SessionAdministration;
use App\Adapter\Http\Action\Api\Session\ListOwnSessionsAction;
use App\Adapter\Http\Action\Api\Session\ListUserSessionsAction;
use App\Adapter\Http\Action\Api\Session\RevokeOwnSessionAction;
use App\Adapter\Http\Action\Api\Session\RevokeUserSessionAction;
use App\Adapter\Http\Input\Account\AccountAuthInput;
use App\Adapter\Http\Input\Account\SessionPageInput;
use App\Adapter\Http\Responder\Api\Session\ListOwnSessionsResponder;
use App\Adapter\Http\Responder\Api\Session\ListUserSessionsResponder;
use App\Adapter\Http\Responder\Api\Session\RevokeOwnSessionResponder;
use App\Adapter\Http\Responder\Api\Session\RevokeUserSessionResponder;
use App\Adapter\Http\Response\AccountResponse;
use App\Adapter\Http\Response\SessionPageResponse;
use App\Adapter\Http\Security\Account\AccountAuthAttempts;
use App\Adapter\Http\Security\Account\AccountCookies;
use App\Adapter\Http\Security\Account\CookieMutationAdmission;
use App\Adapter\Http\Security\Account\ProtectedAccountAccess;
use App\Adapter\Persistence\Access\AccountCatalogWriteLock;
use App\Adapter\Persistence\Access\DbalAccountAuthAttempts;
use App\Adapter\Persistence\Access\GuardedAccountCommit;
use App\Adapter\Persistence\Repository\Access\DoctrineRefreshSessionRepository;
use App\Adapter\Persistence\Repository\Access\DoctrineUserRepository;
use App\Adapter\Persistence\Repository\BaseRepository;
use App\Tests\Unit\Adapter\Persistence\Access\MappedAccountRows;
use ArrayObject;
use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\Authorization\Exception\PrincipalResolutionException;
use Fight\AccessControl\Domain\AccessControl\Authorization\PrincipalPermission;
use Fight\AccessControl\Domain\AccessControl\Authorization\PrincipalRole;
use Fight\AccessControl\Domain\AccessControl\Permission\Permission;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionRepository;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionTier;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Command\RevokeSession;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Exception\SessionAdministrationAuthorizationException;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Query\ListActiveSessions;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Query\SessionView;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshCredential;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSession;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionRepository;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleName;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRepository;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\Common\Adapter\Http\Error\SafeHttpDiagnostics;
use Fight\Common\Adapter\Http\Error\SafeHttpErrorPolicy;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Fight\Common\Application\Repository\TransactionalUnitOfWork;
use Fight\Common\Domain\Collection\ArrayList;
use Fight\Common\Domain\Repository\ResultSet;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Verifies protected session admission and the public session wire contract
 */
#[CoversClass(AccountAdministrationCommit::class)]
#[CoversClass(AccountAuthAttempts::class)]
#[CoversClass(AccountAuthInput::class)]
#[CoversClass(AccountCookies::class)]
#[CoversClass(SessionPageResponse::class)]
#[CoversClass(CookieMutationAdmission::class)]
#[CoversClass(CurrentSessionConflict::class)]
#[CoversClass(DbalAccountAuthAttempts::class)]
#[CoversClass(AccountCatalogWriteLock::class)]
#[CoversClass(GuardedAccountCommit::class)]
#[CoversClass(ListOwnSessionsAction::class)]
#[CoversClass(ListUserSessionsAction::class)]
#[CoversClass(ListOwnSessionsResponder::class)]
#[CoversClass(ListUserSessionsResponder::class)]
#[CoversClass(SessionPageInput::class)]
#[CoversClass(ProtectedAccountAccess::class)]
#[CoversClass(RevokeOwnSessionAction::class)]
#[CoversClass(RevokeUserSessionAction::class)]
#[CoversClass(RevokeOwnSessionResponder::class)]
#[CoversClass(RevokeUserSessionResponder::class)]
#[CoversClass(SessionAdministration::class)]
#[CoversClass(AccountResponse::class)]
#[CoversClass(BaseRepository::class)]
#[CoversClass(DoctrineUserRepository::class)]
#[CoversClass(DoctrineRefreshSessionRepository::class)]
final class ProtectedSessionsTest extends TestCase
{
    use MappedAccountRows;

    private const string ORIGIN = 'https://symfony.example.test';

    /**
     * Projects the allowlisted page without owner identity and rejects ambiguous queries
     */
    public function testSelfListHasBoundedSafeRecords(): void
    {
        $actor = UserId::generate();
        $session = RefreshSessionId::generate();
        $at = new DateTimeImmutable('2026-01-01T01:00:00+01:00');
        $view = new SessionView($session, $actor, $at, $at, $at, $at, true, true);
        $records = ArrayList::of(SessionView::class);
        $records->add($view);

        $queries = $this->createMock(QueryBus::class);
        $queries->expects($this->once())->method('fetch')->with($this->callback(
            static fn(ListActiveSessions $query): bool => $query->getActorId()->equals($actor)
                && $query->getUserId()->equals($actor) && $query->getCurrentSessionId()->equals($session)
                && $query->getPagination()->page() === 2 && $query->getPagination()->perPage() === 1
        ))->willReturn(ResultSet::strict(2, 1, 2, $records));
        $access = $this->access($actor, $session, 'READ_OWN_SESSIONS');
        $action = new ListOwnSessionsAction(
            $this->transport(),
            $access,
            $queries,
            new ListOwnSessionsResponder(new SessionPageResponse(), $this->responder())
        );
        $response = $action->handle(Request::create(self::ORIGIN.'/path?per_page=1&page=2'));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        $time = '2026-01-01T00:00:00+00:00';
        self::assertSame(['status' => 'success', 'data' => [
            'page' => 2, 'per_page' => 1, 'total_pages' => 2, 'total_records' => 2, 'records' => [[
                'session_id'          => $session->toString(),
                'browser_family'      => 'Unknown',
                'device_class'        => 'unknown',
                'created_at'          => $time,
                'last_activity_at'    => $time,
                'idle_expires_at'     => $time,
                'absolute_expires_at' => $time,
                'remembered'          => true,
                'current'             => true
            ]]
        ]], json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR));
        foreach (['page=0', 'page=1001', 'per_page=101', 'page=1&page=2', str_repeat('a', 65)] as $query) {
            $response = $action->handle(Request::create(self::ORIGIN.'/path?'.$query));
            self::assertSame(400, $response->getStatusCode());
        }

        $other = new ListUserSessionsAction(
            $this->transport(),
            $access,
            $queries,
            new ListUserSessionsResponder(new SessionPageResponse(), $this->responder())
        );
        self::assertSame(403, $other->handle(Request::create(self::ORIGIN), $actor->toString())->getStatusCode());
    }

    /**
     * Denies unnamed or absent read authority and rejects administrative self targets
     */
    public function testReadDenialsStaySeparate(): void
    {
        $actor = UserId::generate();
        $session = RefreshSessionId::generate();
        $queries = $this->createMock(QueryBus::class);
        $target = UserId::generate();
        $page = ResultSet::strict(1, 25, 0, ArrayList::of(SessionView::class));
        $queries->expects($this->exactly(3))->method('fetch')->willReturnCallback(
            static function (ListActiveSessions $query) use ($target, $page): ResultSet {
                if (!$query->getUserId()->equals($target)) {
                    throw new SessionAdministrationAuthorizationException();
                }

                return $page;
            }
        );
        $request = Request::create(self::ORIGIN);
        $access = $this->access($actor, $session, 'READ_SESSIONS');
        $format = new SessionPageResponse();
        $failures = $this->responder();
        $ownResponder = new ListOwnSessionsResponder($format, $failures);
        $own = new ListOwnSessionsAction($this->transport(), $access, $queries, $ownResponder);
        $otherResponder = new ListUserSessionsResponder($format, $failures);
        $list = new ListUserSessionsAction($this->transport(), $access, $queries, $otherResponder);
        self::assertSame(403, $own->handle($request)->getStatusCode());
        self::assertSame(403, $list->handle($request, $actor->toString())->getStatusCode());
        self::assertSame(400, $list->handle($request, 'invalid')->getStatusCode());
        self::assertSame(403, $list->handle($request, UserId::generate()->toString())->getStatusCode());
        self::assertSame(200, $list->handle($request, $target->toString())->getStatusCode());
        $ownAccess = $this->access($actor, $session, 'READ_OWN_SESSIONS');
        $deniedOwn = new ListOwnSessionsAction($this->transport(), $ownAccess, $queries, $ownResponder);
        self::assertSame(403, $deniedOwn->handle($request)->getStatusCode());
        $unauthenticated = new ProtectedAccountAccess(static fn() => throw new PrincipalResolutionException());
        $anonymous = new ListOwnSessionsAction(
            $this->transport(),
            $unauthenticated,
            $queries,
            new ListOwnSessionsResponder($format, $failures)
        );
        self::assertSame(401, $anonymous->handle($request)->getStatusCode());
    }

    /**
     * Refuses current and foreign sessions before self-service dispatch
     */
    public function testSelfRevocationIsOwnerOnlyAndCurrentIsLogout(): void
    {
        $actor = UserId::generate();
        $owned = $this->session($actor);
        $foreign = $this->session(UserId::generate());
        $current = RefreshSessionId::generate();
        $sessions = $this->createStub(RefreshSessionRepository::class);
        $sessions->method('getById')->willReturnCallback(static fn(RefreshSessionId $id): RefreshSession =>
            $id->equals($owned->getId()) ? $owned : $foreign);
        $commands = $this->createMock(CommandBus::class);
        $commands->expects($this->exactly(2))->method('execute')->with($this->callback(
            static fn(RevokeSession $command): bool => $command->getActorId()->equals($actor)
                && $command->getTargetSessionId()->equals($owned->getId()) && $command->getReason() === null
        ))->willReturnOnConsecutiveCalls($this->throwException(new ResourceNotFound('private')), null);
        [$action] = $this->revoke($this->access($actor, $current, 'DELETE_OWN_SESSIONS'), $sessions, $commands);
        $response = $action->handle($this->delete('{}'), $current->toString());
        self::assertSame(409, $response->getStatusCode());
        self::assertSame(['status' => 'fail', 'data' => [
            'message' => 'Use Logout for the current session.', 'intent' => 'use_logout'
        ]], json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR));
        $reason = $this->delete('{"reason":"none"}');
        self::assertSame(400, $action->handle($reason, $owned->getId()->toString())->getStatusCode());
        $denied = $action->handle($this->delete('{}'), $foreign->getId()->toString());
        self::assertSame(409, $denied->getStatusCode());
        $lost = $action->handle($this->delete('{}'), $owned->getId()->toString());
        self::assertSame($denied->getContent(), $lost->getContent());
        $inScope = $action->handle($this->delete('{}'), $owned->getId()->toString());
        self::assertSame(200, $inScope->getStatusCode());
    }

    /**
     * Sends only the matched administrative target and normalized restricted reason
     */
    public function testAdministrativeRevocationUsesExplicitOwnerAndReason(): void
    {
        $actor = UserId::generate();
        $current = RefreshSessionId::generate();
        $target = UserId::generate();
        $session = $this->session($target);
        $id = $session->getId()->toString();
        $sessions = $this->createStub(RefreshSessionRepository::class);
        $sessions->method('getById')->willReturn($session);
        $commands = $this->createMock(CommandBus::class);
        $commands->expects($this->exactly(2))->method('execute')->with($this->callback(
            static fn(RevokeSession $command): bool => $command->getActorId()->equals($actor)
                && $command->getCurrentSessionId()->equals($current)
                && $command->getTargetSessionId()->equals($session->getId())
                && $command->getReason()?->toString() === 'Lost device'
        ))->willReturnOnConsecutiveCalls(null, $this->throwException(new ResourceNotFound('private')));
        [$own, $action] = $this->revoke($this->access($actor, $current, 'DELETE_SESSIONS'), $sessions, $commands);
        foreach (['{}', '{"reason":true}', '{"reason":"  "}', '{"reason":"token included"}'] as $body) {
            self::assertSame(400, $action->handle($this->delete($body), $id, $target->toString())->getStatusCode());
        }

        self::assertSame(403, $own->handle($this->delete('{}'), $id)->getStatusCode());
        $body = '{"reason":"  Lost device  "}';
        self::assertSame(403, $action->handle($this->delete($body), $id, $actor->toString())->getStatusCode());
        $unrelated = UserId::generate()->toString();
        self::assertSame(409, $action->handle($this->delete($body), $id, $unrelated)->getStatusCode());
        $response = $action->handle($this->delete($body), $id, $target->toString());
        self::assertSame(200, $response->getStatusCode());
        $lost = $action->handle($this->delete($body), $id, $target->toString());
        self::assertSame(409, $lost->getStatusCode());
        self::assertSame('{"status":"success","data":null}', $response->getContent());
    }

    /**
     * Denies self-targeted administrative revocation after body decoding but before reason validation
     */
    public function testAdministrativeSelfTargetDenialPrecedesReasonValidation(): void
    {
        $actor = UserId::generate();
        $owner = $actor->toString();
        $id = RefreshSessionId::generate()->toString();
        $access = $this->access($actor, RefreshSessionId::generate(), 'DELETE_SESSIONS');
        $sessions = $this->createMock(RefreshSessionRepository::class);
        $sessions->expects($this->never())->method('getById');
        $commands = $this->createMock(CommandBus::class);
        $commands->expects($this->never())->method('execute');
        [, $action] = $this->revoke($access, $sessions, $commands);

        foreach (['[]', '{', '{"reason":"one","reason":"two"}', str_repeat(' ', 4095).'{}'] as $body) {
            self::assertSame(400, $action->handle($this->delete($body), $id, $owner)->getStatusCode());
        }

        $other = UserId::generate()->toString();
        self::assertSame(400, $action->handle($this->delete('{}'), $id, $other)->getStatusCode());
        self::assertSame(403, $action->handle($this->delete('{}'), $id, $owner)->getStatusCode());
    }

    /**
     * Losing the acting session at the transaction boundary prevents self and administrative writes
     */
    public function testRevocationRequiresLiveActingSessionAtCommit(): void
    {
        foreach (['DELETE_OWN_SESSIONS', 'DELETE_SESSIONS'] as $permission) {
            $actor = UserId::generate();
            $owner = $permission === 'DELETE_SESSIONS' ? UserId::generate() : $actor;
            $target = $this->session($owner);
            $current = RefreshSessionId::generate();
            $sessions = $this->createStub(RefreshSessionRepository::class);
            $sessions->method('getById')->willReturn($target);
            /** @var ArrayObject<string, bool> $state */
            $state = new ArrayObject(['live' => true]);
            $principal = new AuthenticatedUserPrincipal($actor, $current, 1, [], [
                new PrincipalPermission(PermissionId::generate(), PermissionName::fromString($permission))
            ]);
            $access = new ProtectedAccountAccess(static fn(): AuthenticatedUserPrincipal =>
                $state['live'] ? $principal : throw new PrincipalResolutionException());
            $atCommit = static function () use ($state): void {
                $state['live'] = false;
            };
            $writes = $this->createMock(CommandBus::class);
            $writes->expects($this->never())->method('execute');
            [$own, $other] = $this->revoke($access, $sessions, $writes, $atCommit);
            $self = $owner->equals($actor);
            $request = $this->delete($self ? '{}' : '{"reason":"Lost device"}');
            $id = $target->getId()->toString();
            $result = $self ? $own->handle($request, $id) : $other->handle($request, $id, $owner->toString());
            self::assertFalse($state['live'], 'The request reached the write boundary after initial admission.');
            self::assertSame(401, $result->getStatusCode());
        }
    }

    /**
     * Checks the exact installed permission and refuses missing live authority
     */
    public function testPackageAdministrationCallbackRequiresManagedAuthority(): void
    {
        $actor = UserId::generate();
        $target = UserId::generate();
        $at = new DateTimeImmutable();
        $permission = Permission::defineManaged(
            PermissionId::generate(),
            PermissionName::fromString('READ_SESSIONS'),
            PermissionTier::SUPER_ADMIN_ONLY,
            $at
        );
        $name = RoleName::fromString(Role::SUPER_ADMIN_NAME);
        $role = Role::defineManaged(RoleId::generate(), $name, [$permission->getId()], $at);
        $user = User::invite($target, EmailAddress::fromString('target@example.test'), $at);
        $users = $this->createStub(UserRepository::class);
        $users->method('getById')->willReturn($user);
        $roles = $this->createStub(RoleRepository::class);
        $roles->method('getByName')->willReturn($role);
        $permissions = $this->createStub(PermissionRepository::class);
        $permissions->method('getByName')->willReturn($permission);
        $principal = new AuthenticatedUserPrincipal($actor, RefreshSessionId::generate(), 1, [
            new PrincipalRole($role->getId(), $role->getName())
        ], [new PrincipalPermission($permission->getId(), $permission->getName())]);
        $access = new ProtectedAccountAccess(static fn(): AuthenticatedUserPrincipal => $principal);
        $read = new SessionAdministration($access, $users, $roles, $permissions, 'READ_SESSIONS');
        $read->assertCanManageSessions($actor, $target);

        $denied = false;
        try {
            $read->assertCanManageSessions($target, $target);
        } catch (SessionAdministrationAuthorizationException) {
            $denied = true;
        }

        self::assertTrue($denied, 'The package actor must match the live bearer.');
        $delete = new SessionAdministration($access, $users, $roles, $permissions, 'DELETE_SESSIONS');
        $this->expectException(SessionAdministrationAuthorizationException::class);
        $delete->assertCanManageSessions($actor, $target);
    }

    /**
     * Builds a synthetic live principal with one declared permission
     */
    private function access(UserId $actor, RefreshSessionId $current, string $permission): ProtectedAccountAccess
    {
        $principal = new AuthenticatedUserPrincipal($actor, $current, 1, [], [
            new PrincipalPermission(PermissionId::generate(), PermissionName::fromString($permission))
        ]);

        return new ProtectedAccountAccess(static fn(): AuthenticatedUserPrincipal => $principal);
    }

    /**
     * Builds the action with real input, commit guard and presentation but without storage
     *
     * @phpstan-param (Closure(): void)|null $atCommit
     *
     * @return array{RevokeOwnSessionAction, RevokeUserSessionAction}
     */
    private function revoke(
        ProtectedAccountAccess $access,
        RefreshSessionRepository $sessions,
        CommandBus $commands,
        ?Closure $atCommit = null
    ): array {
        $clock = $this->createStub(Clock::class);
        $db = $this->createStub(Connection::class);
        $db->method('isTransactionActive')->willReturn(true);
        $db->method('fetchOne')->willReturn('present');
        $attempts = new AccountAuthAttempts(new DbalAccountAuthAttempts($db, $clock), str_repeat('a', 64));
        $unit = $this->createStub(TransactionalUnitOfWork::class);
        $unit->method('commitTransactional')->willReturnCallback(
            static function (callable $operation) use ($atCommit): mixed {
                $atCommit?->__invoke();

                return $operation();
            }
        );
        $guard = new GuardedAccountCommit($unit);
        $dispatch = $this->createStub(CommandBus::class);
        $dispatch->method('execute')->willReturnCallback(
            static function (RevokeSession $command) use ($commands, $guard): void {
                $guard->commitTransactional(static fn() => $commands->execute($command));
            }
        );

        [$lockUser, $lockSession] = $this->mappedIdLocks($db);
        $input = new AccountAuthInput($this->transport(), $attempts, $clock);
        $commit = new AccountAdministrationCommit($db, $lockUser, $lockSession, $access, $guard, $dispatch);
        $responses = $this->responder();

        return [
            new RevokeOwnSessionAction($input, $access, $sessions, $commit, new RevokeOwnSessionResponder($responses)),
            new RevokeUserSessionAction($input, $access, $sessions, $commit, new RevokeUserSessionResponder($responses))
        ];
    }

    /**
     * Builds a same-origin JSON request
     */
    private function delete(string $body): Request
    {
        return Request::create(self::ORIGIN, 'DELETE', server: [
            'HTTP_ORIGIN' => self::ORIGIN, 'CONTENT_TYPE' => 'application/json'
        ], content: $body);
    }

    /**
     * Builds a synthetic usable session owned by the fixture identity
     */
    private function session(UserId $owner): RefreshSession
    {
        $at = new DateTimeImmutable();

        return RefreshSession::start(
            RefreshSessionId::generate(),
            $owner,
            RefreshCredential::fromString(str_repeat('a', 64)),
            $at,
            $at->modify('+1 hour'),
            $at->modify('+2 hours'),
            1,
            false
        );
    }

    /**
     * Builds the exact-origin guard
     */
    private function transport(): CookieMutationAdmission
    {
        return new CookieMutationAdmission(self::ORIGIN, str_repeat('b', 64));
    }

    /**
     * Builds the safe response mapper
     */
    private function responder(): AccountResponse
    {
        return new AccountResponse(
            new AccountCookies(),
            $this->createStub(Clock::class),
            new SafeHttpErrorPolicy(),
            $this->createStub(SafeHttpDiagnostics::class)
        );
    }
}

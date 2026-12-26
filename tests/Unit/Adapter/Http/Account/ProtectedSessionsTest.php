<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Http\Account;

use App\Adapter\Http\Account\CurrentSessionConflict;
use App\Adapter\Http\Account\SessionAdministration;
use App\Adapter\Http\Action\Api\V1\Me\Sessions\ListOwnSessionsAction;
use App\Adapter\Http\Action\Api\V1\Me\Sessions\RevokeOwnSessionAction;
use App\Adapter\Http\Action\Api\V1\Users\Sessions\ListUserSessionsAction;
use App\Adapter\Http\Action\Api\V1\Users\Sessions\RevokeUserSessionAction;
use App\Adapter\Http\Input\Account\AccountAuthInput;
use App\Adapter\Http\Input\Account\SessionPageInput;
use App\Adapter\Http\Responder\Api\V1\Sessions\ListSessionsResponder;
use App\Adapter\Http\Responder\Api\V1\Sessions\RevokeSessionResponder;
use App\Adapter\Http\Response\AccountResponse;
use App\Adapter\Http\Security\Account\AccountAuthAttempts;
use App\Adapter\Http\Security\Account\AccountCookies;
use App\Adapter\Http\Security\Account\CookieMutationAdmission;
use App\Adapter\Http\Security\Account\ProtectedAccountAccess;
use App\Adapter\Persistence\Access\DbalAccountAuthAttempts;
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
use Fight\Common\Domain\Collection\ArrayList;
use Fight\Common\Domain\Repository\ResultSet;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Verifies protected session admission and the public session wire contract
 */
#[CoversClass(AccountAuthAttempts::class)]
#[CoversClass(AccountAuthInput::class)]
#[CoversClass(AccountCookies::class)]
#[CoversClass(CookieMutationAdmission::class)]
#[CoversClass(CurrentSessionConflict::class)]
#[CoversClass(DbalAccountAuthAttempts::class)]
#[CoversClass(ListOwnSessionsAction::class)]
#[CoversClass(ListUserSessionsAction::class)]
#[CoversClass(ListSessionsResponder::class)]
#[CoversClass(SessionPageInput::class)]
#[CoversClass(ProtectedAccountAccess::class)]
#[CoversClass(RevokeOwnSessionAction::class)]
#[CoversClass(RevokeUserSessionAction::class)]
#[CoversClass(RevokeSessionResponder::class)]
#[CoversClass(SessionAdministration::class)]
#[CoversClass(AccountResponse::class)]
final class ProtectedSessionsTest extends TestCase
{
    private const string ORIGIN = 'https://symfony.example.test';

    private const string ROLE = '21999a17-7740-4ee7-98ea-afcfa36838a0';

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
            new ListSessionsResponder($this->responder())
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
            $this->administration($actor, 'READ_SESSIONS'),
            $queries,
            new ListSessionsResponder($this->responder())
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
        $queries->expects($this->exactly(2))->method('fetch')->willReturnCallback(
            static function (ListActiveSessions $query) use ($target, $page): ResultSet {
                if (!$query->getUserId()->equals($target)) {
                    throw new SessionAdministrationAuthorizationException();
                }

                return $page;
            }
        );
        $request = Request::create(self::ORIGIN);
        $access = $this->access($actor, $session, 'READ_SESSIONS');
        $failures = $this->responder();
        $listResponder = new ListSessionsResponder($failures);
        $own = new ListOwnSessionsAction($this->transport(), $access, $queries, $listResponder);
        $list = new ListUserSessionsAction(
            $this->transport(),
            $access,
            $this->administration($target, 'READ_SESSIONS'),
            $queries,
            $listResponder
        );
        self::assertSame(403, $own->handle($request)->getStatusCode());
        self::assertSame(403, $list->handle($request, $actor->toString())->getStatusCode());
        self::assertSame(400, $list->handle($request, 'invalid')->getStatusCode());
        self::assertSame(403, $list->handle($request, UserId::generate()->toString())->getStatusCode());
        self::assertSame(200, $list->handle($request, $target->toString())->getStatusCode());
        $ownAccess = $this->access($actor, $session, 'READ_OWN_SESSIONS');
        $deniedOwn = new ListOwnSessionsAction($this->transport(), $ownAccess, $queries, $listResponder);
        self::assertSame(403, $deniedOwn->handle($request)->getStatusCode());
        $unauthenticated = new ProtectedAccountAccess(static fn() => throw new PrincipalResolutionException());
        $anonymous = new ListOwnSessionsAction(
            $this->transport(),
            $unauthenticated,
            $queries,
            new ListSessionsResponder($failures)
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
        $access = $this->access($actor, $current, 'DELETE_SESSIONS');
        [$own, $action] = $this->revoke($access, $sessions, $commands, $target);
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
     * Checks the exact managed permission before dispatch and retains the package target check
     */
    public function testManagedAuthorityIsCheckedAtAdmission(): void
    {
        $actor = UserId::generate();
        $target = UserId::generate();
        $read = $this->administration($target, 'READ_SESSIONS');
        $principal = $this->access($actor, RefreshSessionId::generate(), 'READ_SESSIONS')->requirePermission(
            'READ_SESSIONS'
        );
        $read->admit($principal, $target, 'READ_SESSIONS');
        $read->assertCanManageSessions($actor, $target);

        $this->expectException(SessionAdministrationAuthorizationException::class);
        $read->admit($principal, $target, 'DELETE_SESSIONS');
    }

    /**
     * Supplies one exact target and a managed permission for administrative requests
     */
    private function administration(UserId $target, string $name): SessionAdministration
    {
        $at = new DateTimeImmutable();
        $permission = Permission::defineManaged(
            PermissionId::generate(),
            PermissionName::fromString($name),
            PermissionTier::SUPER_ADMIN_ONLY,
            $at
        );
        $role = Role::defineManaged(
            RoleId::fromString(self::ROLE),
            RoleName::fromString(Role::SUPER_ADMIN_NAME),
            [$permission->getId()],
            $at
        );
        $users = $this->createStub(UserRepository::class);
        $user = User::invite($target, EmailAddress::fromString('target@example.test'), $at);
        $users->method('getById')->willReturn($user);
        $roles = $this->createStub(RoleRepository::class);
        $roles->method('getByName')->willReturn($role);
        $permissions = $this->createStub(PermissionRepository::class);
        $permissions->method('getByName')->willReturn($permission);

        return new SessionAdministration($users, $roles, $permissions);
    }

    /**
     * Builds a synthetic live principal with one declared permission
     */
    private function access(UserId $actor, RefreshSessionId $current, string $permission): ProtectedAccountAccess
    {
        $principal = new AuthenticatedUserPrincipal($actor, $current, 1, [
            new PrincipalRole(RoleId::fromString(self::ROLE), RoleName::fromString(Role::SUPER_ADMIN_NAME))
        ], [
            new PrincipalPermission(PermissionId::generate(), PermissionName::fromString($permission))
        ]);

        return new ProtectedAccountAccess(static fn(): AuthenticatedUserPrincipal => $principal);
    }

    /**
     * Builds both Actions with real input and presentation
     *
     * @return array{RevokeOwnSessionAction, RevokeUserSessionAction}
     */
    private function revoke(
        ProtectedAccountAccess $access,
        RefreshSessionRepository $sessions,
        CommandBus $commands,
        ?UserId $target = null
    ): array {
        $clock = $this->createStub(Clock::class);
        $db = $this->createStub(Connection::class);
        $attempts = new AccountAuthAttempts(new DbalAccountAuthAttempts($db, $clock), str_repeat('a', 64));
        $input = new AccountAuthInput($this->transport(), $attempts, $clock);
        $responses = new RevokeSessionResponder($this->responder());

        return [
            new RevokeOwnSessionAction($input, $access, $sessions, $commands, $responses),
            new RevokeUserSessionAction(
                $input,
                $access,
                $this->administration($target ?? UserId::generate(), 'DELETE_SESSIONS'),
                $sessions,
                $commands,
                $responses
            )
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

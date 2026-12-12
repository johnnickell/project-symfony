<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Http\Account;

use App\Adapter\Http\Account\AccountAdministrationCommit;
use App\Adapter\Http\Action\Api\ReadInvitationStatusAction;
use App\Adapter\Http\Action\Api\RecoverInvitationAction;
use App\Adapter\Http\Input\Account\AccountAuthInput;
use App\Adapter\Http\Responder\Api\InvitationStatusResponder;
use App\Adapter\Http\Responder\Api\SessionResponder;
use App\Adapter\Http\Security\Account\AccountAuthAttempts;
use App\Adapter\Http\Security\Account\AccountCookies;
use App\Adapter\Http\Security\Account\CookieMutationAdmission;
use App\Adapter\Http\Security\Account\ProtectedAccountAccess;
use App\Adapter\Persistence\Account\DbalAccountAuthAttempts;
use App\Adapter\Persistence\Account\DbalCatalog;
use App\Adapter\Persistence\Account\DbalFirstAdminProgress;
use App\Adapter\Persistence\Account\GuardedAccountCommit;
use App\Tests\Unit\Adapter\Persistence\Account\MappedAccountRows;
use ArrayObject;
use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDeliveryId;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationOrigin;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\ResendInvitationDelivery;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\RetryInvitationDelivery;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Query\InvitationDeliveryStatusView;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\Authorization\PrincipalPermission;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\Query\CredentialDeliveryAbsent;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\User\Command\CorrectPendingInvitation;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\Common\Adapter\Http\Error\SafeHttpErrorPolicy;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Application\Messaging\Event\EventDispatchFailed;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Fight\Common\Application\Repository\TransactionalUnitOfWork;
use Fight\Common\Domain\Messaging\Command\Command;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Verifies authorized invitation reconciliation without interpreting delivery as receipt
 */
#[CoversClass(AccountAdministrationCommit::class)]
#[CoversClass(AccountAuthAttempts::class)]
#[CoversClass(AccountAuthInput::class)]
#[CoversClass(AccountCookies::class)]
#[CoversClass(CookieMutationAdmission::class)]
#[CoversClass(DbalAccountAuthAttempts::class)]
#[CoversClass(DbalCatalog::class)]
#[CoversClass(DbalFirstAdminProgress::class)]
#[CoversClass(GuardedAccountCommit::class)]
#[CoversClass(InvitationStatusResponder::class)]
#[CoversClass(ProtectedAccountAccess::class)]
#[CoversClass(ReadInvitationStatusAction::class)]
#[CoversClass(RecoverInvitationAction::class)]
#[CoversClass(SessionResponder::class)]
final class InvitationRecoveryTest extends TestCase
{
    use MappedAccountRows;

    private const string ORIGIN = 'https://invitation.example.test';

    /**
     * Keeps missing users, missing delivery, and persisted retry status distinct
     */
    public function testStatusUsesReadPermissionAndPackageProjection(): void
    {
        $user = $this->user();
        $id = $user->getId();
        $users = $this->createStub(UserRepository::class);
        $users->method('getById')->willReturn(null, $user, $user);
        $queries = $this->createMock(QueryBus::class);
        $now = new DateTimeImmutable('2026-12-02T00:00:00Z');
        $delivery = ActivationDeliveryId::generate();
        $queries->expects($this->exactly(2))->method('fetch')->willReturn(
            new CredentialDeliveryAbsent(),
            new InvitationDeliveryStatusView(
                $id,
                CredentialDeliveryStatus::RETRY_PENDING,
                $now,
                $delivery,
                ActivationOrigin::PRIVATE_INVITATION
            )
        );
        $request = Request::create(self::ORIGIN);
        $clock = $this->clock();
        $transport = $this->transport();
        $present = new InvitationStatusResponder();
        $attempts = $this->attempts($clock);
        $action = new ReadInvitationStatusAction(
            $transport,
            $this->access('READ_USERS'),
            $attempts,
            $users,
            $queries,
            $present,
            $this->responder()
        );
        $wrong = new ReadInvitationStatusAction(
            $transport,
            $this->access('MANAGE_USER_INVITATIONS'),
            $attempts,
            $users,
            $queries,
            $present,
            $this->responder()
        );
        self::assertSame(403, $wrong->handle($request, $id->toString())->getStatusCode());
        self::assertSame(404, $action->handle($request, $id->toString())->getStatusCode());
        self::assertSame('{"status":"success","data":null}', $action->handle($request, $id->toString())->getContent());
        $status = $action->handle($request, $id->toString());
        self::assertSame(['status' => 'success', 'data' => [
            'user_id'                => $id->toString(),
            'status'                 => 'retry_pending',
            'expires_at'             => '2026-12-02T00:00:00+00:00',
            'activation_delivery_id' => $delivery->toString(),
            'origin'                 => 'private_invitation'
        ]], json_decode((string) $status->getContent(), true, flags: JSON_THROW_ON_ERROR));
    }

    /**
     * Keeps reserved bootstrap identity outside recovery and maps only the three admitted intents
     */
    public function testRecoveryDispatchesExactBoundedIntentAndDoesNotRetry(): void
    {
        $target = $this->user();
        $id = $target->getId()->toString();
        $users = $this->createStub(UserRepository::class);
        $users->method('getById')->willReturn($target);
        $bootstrap = $this->createStub(Connection::class);
        $bootstrap->method('fetchOne')->willReturn(1, false, false, false, false, false, false, false, 1);
        $guard = $this->guard();
        $access = $this->access('MANAGE_USER_INVITATIONS');
        $commands = $this->createMock(CommandBus::class);
        $seen = [];
        $commands->expects($this->exactly(4))->method('execute')->willReturnCallback(
            static function (Command $command) use (&$seen, $guard): void {
                $guard->commitTransactional(static function () use (&$seen, $command): void {
                    $seen[] = $command;
                });
                if ($command instanceof RetryInvitationDelivery) {
                    throw new EventDispatchFailed([]);
                }

                if ($command instanceof ResendInvitationDelivery) {
                    throw new ResourceNotFound('private');
                }
            }
        );
        $clock = $this->clock();
        $transport = $this->transport();
        $attempts = $this->attempts($clock);
        $action = new RecoverInvitationAction(
            $transport,
            new AccountAuthInput($transport, $attempts, $clock),
            $access,
            $attempts,
            $users,
            new DbalFirstAdminProgress($bootstrap, $users),
            $this->commit($access, $guard, $commands),
            $this->responder()
        );
        $post = Request::create(self::ORIGIN, 'POST', server: ['HTTP_ORIGIN' => self::ORIGIN]);
        $post->headers->remove('Content-Type');

        $patch = static fn(string $body): Request => Request::create(self::ORIGIN, 'PATCH', server: [
            'HTTP_ORIGIN' => self::ORIGIN, 'CONTENT_TYPE' => 'application/json'
        ], content: $body);
        $extra = Request::create(self::ORIGIN, 'POST', server: ['HTTP_ORIGIN' => self::ORIGIN], content: '{}');
        self::assertSame(400, $action->handle($extra, $id, 'retry')->getStatusCode());
        self::assertSame(403, $action->handle($post, $id, 'retry')->getStatusCode());
        self::assertSame(400, $action->handle($patch('{"email":false}'), $id, 'email')->getStatusCode());
        self::assertSame(400, $action->handle($patch('{"email":"not an address"}'), $id, 'email')->getStatusCode());
        self::assertSame(503, $action->handle($post, $id, 'retry')->getStatusCode());
        self::assertSame(409, $action->handle($post, $id, 'resend')->getStatusCode());
        $recovered = $action->handle($patch('{"email":"Updated@example.test"}'), $id, 'email');
        self::assertSame(200, $recovered->getStatusCode());
        self::assertSame('{"status":"success","data":null}', $recovered->getContent());
        self::assertInstanceOf(RetryInvitationDelivery::class, $seen[0]);
        self::assertInstanceOf(ResendInvitationDelivery::class, $seen[1]);
        self::assertInstanceOf(CorrectPendingInvitation::class, $seen[2]);
        self::assertSame($id, $seen[2]->getUserId()->toString());
        self::assertSame('updated@example.test', $seen[2]->getEmail()->toString());
        $reservedAtCommit = $action->handle($post, $id, 'retry');
        self::assertSame(403, $reservedAtCommit->getStatusCode(), 'Recheck bootstrap under the lock.');
        self::assertCount(3, $seen);
    }

    /**
     * Rejects all recovery commands if the synthetic actor loses permission after request admission
     */
    public function testRecoveryRequiresAuthorityAtCommit(): void
    {
        $target = $this->user();
        $users = $this->createStub(UserRepository::class);
        $users->method('getById')->willReturn($target);
        $bootstrap = $this->createStub(Connection::class);
        $bootstrap->method('fetchOne')->willReturn(false);
        $actor = UserId::generate();
        $session = RefreshSessionId::generate();
        $allowed = new AuthenticatedUserPrincipal($actor, $session, 1, [], [
            new PrincipalPermission(PermissionId::generate(), PermissionName::fromString('MANAGE_USER_INVITATIONS'))
        ]);
        $denied = new AuthenticatedUserPrincipal($actor, $session, 1, [], []);
        /** @var ArrayObject<string, bool> $state */
        $state = new ArrayObject(['atCommit' => false]);
        $access = new ProtectedAccountAccess(static fn(): AuthenticatedUserPrincipal =>
            $state['atCommit'] ? $denied : $allowed);
        $guard = $this->guard(static function () use ($state): void {
            $state['atCommit'] = true;
        });
        $commands = $this->createStub(CommandBus::class);
        $writes = [];
        $commands->method('execute')->willReturnCallback(
            static function (Command $command) use ($guard, &$writes): void {
                $guard->commitTransactional(static function () use (&$writes, $command): void {
                    $writes[] = $command::class;
                });
            }
        );
        $clock = $this->clock();
        $transport = $this->transport();
        $attempts = $this->attempts($clock);
        $action = new RecoverInvitationAction(
            $transport,
            new AccountAuthInput($transport, $attempts, $clock),
            $access,
            $attempts,
            $users,
            new DbalFirstAdminProgress($bootstrap, $users),
            $this->commit($access, $guard, $commands),
            $this->responder()
        );
        $post = Request::create(self::ORIGIN, 'POST', server: ['HTTP_ORIGIN' => self::ORIGIN]);
        $post->headers->remove('Content-Type');

        $patch = Request::create(self::ORIGIN, 'PATCH', server: [
            'HTTP_ORIGIN' => self::ORIGIN, 'CONTENT_TYPE' => 'application/json'
        ], content: '{"email":"updated@example.test"}');
        foreach (['retry', 'resend', 'email'] as $operation) {
            $state['atCommit'] = false;
            $request = $operation === 'email' ? $patch : $post;
            $result = $action->handle($request, $target->getId()->toString(), $operation);
            self::assertTrue($state['atCommit'], 'The already-admitted operation must reach the transaction boundary.');
            self::assertSame(403, $result->getStatusCode(), $operation);
            self::assertSame([], $writes, 'No User, grant, delivery or audit work may run inside the transaction.');
        }
    }

    /**
     * Supplies the existing guard with synthetic locked identities
     */
    private function commit(
        ProtectedAccountAccess $access,
        GuardedAccountCommit $guard,
        CommandBus $commands
    ): AccountAdministrationCommit {
        $db = $this->createStub(Connection::class);
        $db->method('isTransactionActive')->willReturn(true);
        $db->method('fetchOne')->willReturn('present');

        return new AccountAdministrationCommit($db, $this->mappedIdLocks($db), $access, $guard, $commands);
    }

    /**
     * Runs the callback at a simulated transaction boundary
     *
     * @phpstan-param (Closure(): void)|null $atCommit
     */
    private function guard(?Closure $atCommit = null): GuardedAccountCommit
    {
        $unit = $this->createStub(TransactionalUnitOfWork::class);
        $unit->method('commitTransactional')->willReturnCallback(
            static function (callable $operation) use ($atCommit): mixed {
                $atCommit?->__invoke();

                return $operation();
            }
        );

        return new GuardedAccountCommit($unit);
    }

    /**
     * Creates an isolated pending User
     */
    private function user(): User
    {
        $email = EmailAddress::fromString('synthetic@example.test');

        return User::invite(UserId::generate(), $email, new DateTimeImmutable());
    }

    /**
     * Creates an in-memory authenticated snapshot
     */
    private function access(string $name): ProtectedAccountAccess
    {
        $principal = new AuthenticatedUserPrincipal(UserId::generate(), RefreshSessionId::generate(), 1, [], [
            new PrincipalPermission(PermissionId::generate(), PermissionName::fromString($name))
        ]);

        return new ProtectedAccountAccess(static fn(): AuthenticatedUserPrincipal => $principal);
    }

    /**
     * Supplies a fixed clock to request admission
     */
    private function clock(): Clock
    {
        $clock = $this->createStub(Clock::class);
        $clock->method('now')->willReturn(new DateTimeImmutable('2026-12-02T00:00:00Z'));

        return $clock;
    }

    /**
     * Bypasses storage in a test of request and dispatch behavior
     */
    private function attempts(Clock $clock): AccountAuthAttempts
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('transactional')->willReturn(null);

        return new AccountAuthAttempts(new DbalAccountAuthAttempts($connection, $clock), str_repeat('a', 64));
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
    private function responder(): SessionResponder
    {
        return new SessionResponder(new AccountCookies(), $this->clock(), new SafeHttpErrorPolicy());
    }
}

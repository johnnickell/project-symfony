<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Http\Account;

use App\Adapter\Http\Account\AccountAdministrationCommit;
use App\Adapter\Http\Account\AccountInvitationRecovery;
use App\Adapter\Http\Action\Api\Invitation\CorrectInvitationEmailAction;
use App\Adapter\Http\Action\Api\Invitation\ReadInvitationStatusAction;
use App\Adapter\Http\Action\Api\Invitation\ResendInvitationAction;
use App\Adapter\Http\Action\Api\Invitation\RetryInvitationAction;
use App\Adapter\Http\Input\Account\AccountAuthInput;
use App\Adapter\Http\Responder\Api\Invitation\CorrectInvitationEmailResponder;
use App\Adapter\Http\Responder\Api\Invitation\InvitationStatusResponder;
use App\Adapter\Http\Responder\Api\Invitation\ResendInvitationResponder;
use App\Adapter\Http\Responder\Api\Invitation\RetryInvitationResponder;
use App\Adapter\Http\Response\AccountResponse;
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
use Fight\Common\Adapter\Http\Error\SafeHttpDiagnostics;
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
#[CoversClass(AccountCatalogWriteLock::class)]
#[CoversClass(GuardedAccountCommit::class)]
#[CoversClass(InvitationStatusResponder::class)]
#[CoversClass(ProtectedAccountAccess::class)]
#[CoversClass(ReadInvitationStatusAction::class)]
#[CoversClass(AccountInvitationRecovery::class)]
#[CoversClass(RetryInvitationAction::class)]
#[CoversClass(ResendInvitationAction::class)]
#[CoversClass(CorrectInvitationEmailAction::class)]
#[CoversClass(RetryInvitationResponder::class)]
#[CoversClass(ResendInvitationResponder::class)]
#[CoversClass(CorrectInvitationEmailResponder::class)]
#[CoversClass(AccountResponse::class)]
#[CoversClass(BaseRepository::class)]
#[CoversClass(DoctrineUserRepository::class)]
#[CoversClass(DoctrineRefreshSessionRepository::class)]
final class AccountInvitationRecoveryTest extends TestCase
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
        $users->method('getById')->willReturn(null, $user, $user, $user);
        $queries = $this->createMock(QueryBus::class);
        $now = new DateTimeImmutable('2026-12-02T00:00:00Z');
        $delivery = ActivationDeliveryId::generate();
        $queries->expects($this->exactly(3))->method('fetch')->willReturn(
            new CredentialDeliveryAbsent(),
            new InvitationDeliveryStatusView(
                $id,
                CredentialDeliveryStatus::RETRY_PENDING,
                $now,
                $delivery,
                ActivationOrigin::PRIVATE_INVITATION
            ),
            new InvitationDeliveryStatusView(
                $id,
                CredentialDeliveryStatus::PENDING,
                $now,
                $delivery,
                ActivationOrigin::PRIVATE_INVITATION,
                bootstrap: true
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
        self::assertSame(404, $action->handle($request, $id->toString())->getStatusCode());
    }

    /**
     * Keeps the marked bootstrap invitation outside HTTP recovery and maps only the three admitted intents
     */
    public function testRecoveryDispatchesExactBoundedIntentAndDoesNotRetry(): void
    {
        $target = $this->user();
        $id = $target->getId()->toString();
        $users = $this->createStub(UserRepository::class);
        $users->method('getById')->willReturn($target);
        $queries = $this->createStub(QueryBus::class);
        $marked = new InvitationDeliveryStatusView(
            $target->getId(),
            CredentialDeliveryStatus::RETRY_PENDING,
            $this->clock()->now(),
            ActivationDeliveryId::generate(),
            ActivationOrigin::PRIVATE_INVITATION,
            bootstrap: true
        );
        $ordinary = new InvitationDeliveryStatusView(
            $target->getId(),
            CredentialDeliveryStatus::RETRY_PENDING,
            $this->clock()->now(),
            ActivationDeliveryId::generate(),
            ActivationOrigin::PRIVATE_INVITATION
        );
        $queries->method('fetch')->willReturn(
            $marked,
            $ordinary,
            $ordinary,
            $ordinary,
            $ordinary,
            $ordinary,
            $ordinary,
            $ordinary,
            $marked,
            $ordinary,
            $ordinary,
            $ordinary,
            $ordinary
        );
        $guard = $this->guard();
        $access = $this->access('MANAGE_USER_INVITATIONS');
        $commands = $this->createMock(CommandBus::class);
        $seen = [];
        $commands->expects($this->exactly(6))->method('execute')->willReturnCallback(
            static function (Command $command) use (&$seen, $guard): void {
                $guard->commitTransactional(static function () use (&$seen, $command): void {
                    $seen[] = $command;
                });
                if ($command instanceof RetryInvitationDelivery && count($seen) === 1) {
                    throw new EventDispatchFailed([]);
                }

                if ($command instanceof ResendInvitationDelivery && count($seen) === 2) {
                    throw new ResourceNotFound('private');
                }
            }
        );
        $clock = $this->clock();
        $transport = $this->transport();
        $attempts = $this->attempts($clock);
        $recovery = new AccountInvitationRecovery(
            $attempts,
            $users,
            $queries,
            $this->commit($access, $guard, $commands)
        );
        $responses = $this->responder();
        $retry = new RetryInvitationAction($transport, $access, $recovery, new RetryInvitationResponder($responses));
        $resend = new ResendInvitationAction($transport, $access, $recovery, new ResendInvitationResponder($responses));
        $correct = new CorrectInvitationEmailAction(
            new AccountAuthInput($transport, $attempts, $clock),
            $access,
            $recovery,
            new CorrectInvitationEmailResponder($responses)
        );
        $post = Request::create(self::ORIGIN, 'POST', server: ['HTTP_ORIGIN' => self::ORIGIN]);
        $post->headers->remove('Content-Type');

        $patch = static fn(string $body): Request => Request::create(self::ORIGIN, 'PATCH', server: [
            'HTTP_ORIGIN' => self::ORIGIN, 'CONTENT_TYPE' => 'application/json'
        ], content: $body);
        $extra = Request::create(self::ORIGIN, 'POST', server: ['HTTP_ORIGIN' => self::ORIGIN], content: '{}');
        self::assertSame(400, $retry->handle($extra, $id)->getStatusCode());
        self::assertSame(403, $retry->handle($post, $id)->getStatusCode());
        self::assertSame(400, $correct->handle($patch('{"email":false}'), $id)->getStatusCode());
        self::assertSame(400, $correct->handle($patch('{"email":"not an address"}'), $id)->getStatusCode());
        self::assertSame(503, $retry->handle($post, $id)->getStatusCode());
        self::assertSame(409, $resend->handle($post, $id)->getStatusCode());
        $recovered = $correct->handle($patch('{"email":"Updated@example.test"}'), $id);
        self::assertSame(200, $recovered->getStatusCode());
        self::assertSame('{"status":"success","data":null}', $recovered->getContent());
        self::assertInstanceOf(RetryInvitationDelivery::class, $seen[0]);
        self::assertInstanceOf(ResendInvitationDelivery::class, $seen[1]);
        self::assertInstanceOf(CorrectPendingInvitation::class, $seen[2]);
        self::assertSame($id, $seen[2]->getUserId()->toString());
        self::assertSame('updated@example.test', $seen[2]->getEmail()->toString());
        $reservedAtCommit = $retry->handle($post, $id);
        self::assertSame(403, $reservedAtCommit->getStatusCode(), 'Recheck bootstrap under the lock.');
        self::assertCount(3, $seen);

        self::assertSame(200, $retry->handle($post, $id)->getStatusCode());
        self::assertSame(200, $resend->handle($post, $id)->getStatusCode());
        self::assertInstanceOf(RetryInvitationDelivery::class, $seen[3]);
        self::assertInstanceOf(ResendInvitationDelivery::class, $seen[4]);
    }

    /**
     * Rejects all recovery commands if the synthetic actor loses permission after request admission
     */
    public function testRecoveryRequiresAuthorityAtCommit(): void
    {
        $target = $this->user();
        $users = $this->createStub(UserRepository::class);
        $users->method('getById')->willReturn($target);
        $queries = $this->createStub(QueryBus::class);
        $queries->method('fetch')->willReturn(new CredentialDeliveryAbsent());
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
        $recovery = new AccountInvitationRecovery(
            $attempts,
            $users,
            $queries,
            $this->commit($access, $guard, $commands)
        );
        $responses = $this->responder();
        $retry = new RetryInvitationAction($transport, $access, $recovery, new RetryInvitationResponder($responses));
        $resend = new ResendInvitationAction($transport, $access, $recovery, new ResendInvitationResponder($responses));
        $correct = new CorrectInvitationEmailAction(
            new AccountAuthInput($transport, $attempts, $clock),
            $access,
            $recovery,
            new CorrectInvitationEmailResponder($responses)
        );
        $post = Request::create(self::ORIGIN, 'POST', server: ['HTTP_ORIGIN' => self::ORIGIN]);
        $post->headers->remove('Content-Type');

        $patch = Request::create(self::ORIGIN, 'PATCH', server: [
            'HTTP_ORIGIN' => self::ORIGIN, 'CONTENT_TYPE' => 'application/json'
        ], content: '{"email":"updated@example.test"}');
        foreach (['retry' => $retry, 'resend' => $resend, 'email' => $correct] as $operation => $action) {
            $state['atCommit'] = false;
            $request = $operation === 'email' ? $patch : $post;
            $result = $action->handle($request, $target->getId()->toString());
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

        [$lockUser, $lockSession] = $this->mappedIdLocks($db);

        return new AccountAdministrationCommit($db, $lockUser, $lockSession, $access, $guard, $commands);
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
    private function responder(): AccountResponse
    {
        return new AccountResponse(
            new AccountCookies(),
            $this->clock(),
            new SafeHttpErrorPolicy(),
            $this->createStub(SafeHttpDiagnostics::class)
        );
    }
}

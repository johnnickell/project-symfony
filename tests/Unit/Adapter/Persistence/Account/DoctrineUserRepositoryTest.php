<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Persistence\Account;

use App\Adapter\Persistence\Account\StoredUser;
use App\Adapter\Persistence\Repository\Account\DoctrineRefreshSessionRepository;
use App\Adapter\Persistence\Repository\Account\DoctrineUserRepository;
use App\Adapter\Persistence\Repository\BaseRepository;
use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Result;
use Fight\AccessControl\Application\AccessControl\PasswordResetGrant\Service\PasswordResetRevocationService;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetCredential;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrant;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrantRepository;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshCredential;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSession;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleName;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRepository;
use Fight\AccessControl\Domain\AccessControl\User\Exception\DuplicateEmailException;
use Fight\AccessControl\Domain\AccessControl\User\PasswordHash;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserState;
use Fight\Common\Domain\Exception\DomainException;
use Fight\Common\Domain\Repository\Pagination;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

/**
 * Class DoctrineUserRepositoryTest
 */
#[CoversClass(BaseRepository::class)]
#[CoversClass(DoctrineUserRepository::class)]
#[CoversClass(StoredUser::class)]
#[UsesClass(DoctrineRefreshSessionRepository::class)]
final class DoctrineUserRepositoryTest extends TestCase
{
    use MappedAccountRows;

    private const string ID = '018bcfe5-6800-7000-8000-000000000011';

    private const string ROLE = '018bcfe5-6800-7000-8000-000000000012';

    private const string HASH = '$2y$04$ZYf6EV4jj1GkNPlm1NjPF.h11SiMt7wQAR.QIY4cKdC/6PFWi9Lwq';

    /**
     * Restores complete identity authority without treating a reservation as a login address
     */
    public function testCanonicalLookupDoesNotResolveAReservation(): void
    {
        $user = self::active();
        $user->assignRole(RoleId::fromString(self::ROLE), self::time());
        $user->requestEmailChange(EmailAddress::fromString('Next@example.test'), self::time());

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->exactly(3))->method('executeQuery')->willReturnCallback(
            function (string $sql, array $params) use ($user): Result {
                self::assertStringContainsString('account_user_email_claim', $sql);
                self::assertSame(strtolower($params[0]), $params[0]);

                return $this->databaseResult(StoredUser::state($user));
            }
        );
        $repository = $this->repository($connection);

        $current = $repository->getByEmail(EmailAddress::fromString('OWNER@Example.Test'));
        self::assertNull($repository->getByEmail(EmailAddress::fromString('next@example.test')));
        self::assertNotNull($current);
        self::assertSame('Owner@example.test', $current->getEmail()->toString());
        self::assertSame('Next@example.test', $current->getPendingEmailChange()?->toString());
        self::assertSame(self::HASH, $current->getPasswordHash()?->toString());
        self::assertSame('2026-12-02 12:00:00.123456', $current->getUpdatedAt()->format('Y-m-d H:i:s.u'));
        self::assertSame(1, $current->getAuthenticationAuthorityRevision());
        self::assertSame(1, $current->getEmailChangeReservationRevision());
        self::assertTrue($current->hasRole(RoleId::fromString(self::ROLE)));
        self::assertNotNull($repository->getByEmail($current->getEmail()));
    }

    /**
     * Does not reuse identity authority after the stored row disappears
     */
    public function testExactLookupDoesNotCacheTheUser(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('executeQuery')->willReturn(
            $this->databaseResult(StoredUser::state(self::pending())),
            $this->databaseResult()
        );
        $repository = $this->repository($connection);
        $id = UserId::fromString(self::ID);
        self::assertTrue($repository->getById($id)?->getId()->equals($id));
        self::assertNull($repository->getById($id));
    }

    /**
     * Refuses malformed stored Role assignments
     */
    public function testMalformedStoredRoleListFailsClosed(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('executeQuery')->willReturn(
            $this->databaseResult(['role_ids' => '[17]'] + StoredUser::state(self::pending()))
        );
        $this->expectException(UnexpectedValueException::class);

        $this->repository($connection)->getById(UserId::fromString(self::ID));
    }

    /**
     * Pages sorted identities and retains total on an empty page
     */
    public function testPagingUsesStableOrderAndTheFullTotal(): void
    {
        $connection = $this->createMock(Connection::class);
        $pageSql = [];
        $connection->expects($this->exactly(4))->method('executeQuery')->willReturnCallback(
            function (string $sql) use (&$pageSql): Result {
                if (str_contains($sql, 'COUNT(')) {
                    return $this->scalarResult(['sclr_0' => '1']);
                }

                $pageSql[] = $sql;

                $rows = count($pageSql) === 1 ? [StoredUser::state(self::pending())] : [];

                return $this->databaseResult(...$rows);
            }
        );
        $repository = $this->repository($connection);
        $first = $repository->getAll(Pagination::strict(1, 2, ['created_at' => 'desc']));
        $pastEnd = $repository->getAll(Pagination::strict(2, 2, ['created_at' => 'desc']));

        self::assertCount(1, $first);
        self::assertSame(1, $pastEnd->totalRecords());
        self::assertCount(0, $pastEnd);
        self::assertMatchesRegularExpression('/ORDER BY \w+\.created_at DESC, \w+\.id ASC LIMIT 2$/', $pageSql[0]);
        self::assertStringEndsWith('LIMIT 2 OFFSET 2', $pageSql[1]);
    }

    /**
     * Rejects an unsupported sort before querying storage
     */
    public function testUserNameSortIsNotSupported(): void
    {
        $this->expectException(DomainException::class);

        $this->repository($this->createStub(Connection::class))->getAll(Pagination::strict(1, 1, ['name' => 'ASC']));
    }

    /**
     * Rejects an unbounded page before querying storage
     */
    public function testOversizedPageIsRejected(): void
    {
        $this->expectException(DomainException::class);

        $this->repository($this->createStub(Connection::class))->getAll(Pagination::strict(1, 101));
    }

    /**
     * Rejects secondary sort options that would displace the ascending ID tie-breaker
     */
    public function testExplicitTieBreakIsRejected(): void
    {
        $this->expectException(DomainException::class);
        $page = Pagination::strict(1, 1, ['created_at' => 'DESC', 'id' => 'DESC']);

        $this->repository($this->createStub(Connection::class))->getAll($page);
    }

    /**
     * Requires a transaction for recovery admission
     */
    public function testRecoveryCannotBeAdmittedByAnOrdinaryRead(): void
    {
        $this->expectException(LogicException::class);

        $this->repository($this->createStub(Connection::class))->validateRecoveryAuthority(self::active());
    }

    /**
     * Rechecks complete recovery state under the User lock
     */
    public function testRecoveryComparesEvenAReservationOnlyChange(): void
    {
        $expected = self::active();
        $row = StoredUser::state($expected);
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->expects($this->exactly(3))->method('executeQuery')->with(
            $this->stringContains('FOR UPDATE'),
            [self::ID]
        )->willReturnCallback($this->projectionSequence(
            $row,
            ['reservation_revision' => 1] + $row,
            StoredUser::state(self::pending())
        ));
        $repository = $this->repository($connection);

        self::assertTrue($repository->validateRecoveryAuthority($expected));
        self::assertFalse($repository->validateRecoveryAuthority($expected));
        self::assertFalse($repository->validateRecoveryAuthority(self::pending()));
    }

    /**
     * Does not let a stale snapshot or invalid lifecycle transition change authority
     */
    public function testStaleAndInvalidTransitionsDoNotWrite(): void
    {
        $user = self::active();
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('executeQuery')->willReturnCallback($this->projectionSequence(
            false,
            StoredUser::state($user),
            StoredUser::state($user)
        ));
        $connection->expects($this->never())->method('transactional');
        $repository = $this->repository($connection);
        $disabled = clone $user;
        $disabled->disable(self::time());

        $forged = clone $disabled;
        $forged->assignRole(RoleId::fromString(self::ROLE), self::time());

        self::assertFalse($repository->replaceLifecycleState($user, $disabled));
        self::assertFalse($repository->replaceLifecycleState($user, $user));
        self::assertFalse($repository->replaceLifecycleState($user, $forged));
    }

    /**
     * Rejects an authority replacement without a password hash
     */
    public function testPendingStateCannotBePersistedAsNewAuthenticationAuthority(): void
    {
        $user = self::pending();
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('executeQuery')->willReturnCallback($this->projectionSequence(StoredUser::state($user)));
        $connection->expects($this->never())->method('executeStatement');

        self::assertFalse($this->repository($connection)->replaceAuthenticationAuthority($user, $user));
    }

    /**
     * Cancels obsolete reset material before storing lifecycle or password changes
     */
    public function testAuthorityChangesEnterTheResetCancellationBoundary(): void
    {
        $user = self::active();
        $disabled = clone $user;
        $disabled->disable(self::time());

        $newPassword = clone $user;
        $newPassword->changePassword(PasswordHash::fromString(self::HASH), self::time());

        $deleted = clone $disabled;
        $deleted->delete(self::time());

        $pending = clone $deleted;
        $pending->restore(UserState::PENDING_ACTIVATION, self::time());

        $restored = clone $deleted;
        $restored->restore(UserState::ACTIVE, self::time());

        $enabled = clone $disabled;
        $enabled->enable(self::time());

        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('transactional')->willReturnCallback(static fn(Closure $operation) => $operation());
        $connection->method('executeQuery')->willReturnCallback($this->projectionSequence(
            StoredUser::state($user),
            StoredUser::state($user),
            StoredUser::state($disabled),
            StoredUser::state($deleted),
            StoredUser::state($deleted),
            StoredUser::state($disabled)
        ));
        $grant = PasswordResetGrant::issue(
            $user->getId(),
            PasswordResetCredential::fromString(str_repeat('b', 64)),
            self::time(),
            self::time()->modify('+5 minutes'),
            $user->getEmail(),
            'synthetic ciphertext',
            $user->getRecoveryAuthority()
        );
        $reset = $this->createMock(PasswordResetGrantRepository::class);
        $reset->expects($this->exactly(6))->method('getLatestByUserId')->with($user->getId())
            ->willReturn($grant, null, null, null, null, null);
        $reset->expects($this->once())->method('replace')->with(
            $grant,
            $this->callback(static fn(PasswordResetGrant $cancelled): bool => $cancelled->isRevoked()
                && !$cancelled->getDelivery()->hasRecoverableMaterial())
        )->willReturn(true);
        $connection->expects($this->exactly(6))->method('executeStatement')->with(
            $this->stringStartsWith('UPDATE account_user ')
        );
        $repository = $this->repository($connection, resets: $reset);

        self::assertTrue($repository->replaceLifecycleState($user, $disabled));
        self::assertTrue($repository->replaceAuthenticationAuthority($user, $newPassword));
        self::assertTrue($repository->replaceLifecycleState($disabled, $deleted));
        self::assertTrue($repository->replaceLifecycleState($deleted, $pending));
        self::assertTrue($repository->replaceLifecycleState($deleted, $restored));
        self::assertTrue($repository->replaceLifecycleState($disabled, $enabled));
    }

    /**
     * Correlates and inserts the session only after the User is fenced
     */
    public function testActivationAndLoginUseTheSameAuthorityFenceAsSessionInsertion(): void
    {
        $user = self::pending();
        $active = self::active();
        $login = clone $active;
        $login->recordSuccessfulLogin(self::time());

        $connection = $this->createStub(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('transactional')->willReturnCallback(static fn(Closure $operation) => $operation());
        $operations = [];
        $connection->method('fetchOne')->willReturn(false);
        $rows = [StoredUser::state($user), StoredUser::state($active)];
        $connection->method('executeQuery')->willReturnCallback(
            function (string $sql) use (&$operations, &$rows): Result {
                $operations[] = str_ends_with($sql, 'FOR UPDATE') ? 'lock-user' : 'read-user';

                return $this->projectedResult($sql, array_shift($rows));
            }
        );
        $connection->method('executeStatement')->willReturnCallback(
            static function (string $sql) use (&$operations): int {
                self::assertStringStartsWith('UPDATE account_user ', $sql);
                $operations[] = 'account_user';

                return 1;
            }
        );
        $connection->method('insert')->willReturnCallback(static function (string $table) use (&$operations): int {
            $operations[] = $table;

            return 1;
        });
        $session = RefreshSession::start(
            RefreshSessionId::generate(),
            $user->getId(),
            RefreshCredential::fromString(str_repeat('a', 64)),
            self::time(),
            self::time()->modify('+5 minutes'),
            self::time()->modify('+1 hour'),
            1,
            false
        );
        $repository = $this->repository($connection);

        self::assertFalse($repository->replaceAuthenticationAuthorityAndAddRefreshSession(
            $user,
            $active,
            $session->revoke()
        ));
        self::assertTrue($repository->replaceAuthenticationAuthorityAndAddRefreshSession($user, $active, $session));
        self::assertTrue($repository->replaceAuthenticationAuthority($active, $login));
        self::assertSame([
            'lock-user', 'account_user', 'account_refresh_session', 'account_refresh_digest',
            'lock-user', 'account_user'
        ], $operations);
    }

    /**
     * Cannot store first-admin activation before the reserved assignment has completed
     */
    public function testRejectsActivationForUnfinishedFirstAdmin(): void
    {
        $user = self::pending();
        $active = self::active();
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('transactional')->willReturnCallback(static fn (Closure $work): mixed => $work());
        $connection->method('executeQuery')->willReturnCallback($this->projectionSequence(StoredUser::state($user)));
        $connection->expects($this->once())->method('fetchOne')->with(
            'SELECT 1 FROM account_first_admin WHERE id = 1 AND user_id = ? AND completed = FALSE',
            [$user->getId()->toString()]
        )->willReturn(1);
        $connection->expects($this->never())->method('executeStatement');
        $connection->expects($this->never())->method('insert');

        self::assertFalse($this->repository($connection)->replaceAuthenticationAuthority($user, $active));
    }

    /**
     * Acquires, promotes and releases only the identity's own email claims
     */
    public function testReservationPromotionAndReleaseUseOneClaimNamespace(): void
    {
        $user = self::active();
        $reserved = clone $user;
        $reserved->requestEmailChange(EmailAddress::fromString('NEXT@example.test'), self::time());

        $released = clone $reserved;
        $released->expireEmailChange(self::time());

        $promoted = clone $reserved;
        $promoted->confirmEmailChange(self::time());

        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('transactional')->willReturnCallback(static fn(Closure $operation) => $operation());
        $connection->method('executeQuery')->willReturnCallback($this->projectionSequence(
            StoredUser::state($user),
            StoredUser::state($reserved),
            StoredUser::state($reserved)
        ));
        $connection->expects($this->once())->method('insert')->with(
            'account_user_email_claim',
            ['email' => 'next@example.test', 'user_id' => self::ID]
        );
        $deleted = [];
        $connection->expects($this->exactly(5))->method('executeStatement')->willReturnCallback(
            static function (string $sql, array $parameters) use (&$deleted): int {
                if (str_starts_with($sql, 'DELETE FROM account_user_email_claim ')) {
                    $deleted[] = ['account_user_email_claim', self::writtenColumns($sql, $parameters)];
                }

                return 1;
            }
        );
        $repository = $this->repository($connection);

        self::assertTrue($repository->replaceEmailChangeReservation($user, $reserved));
        self::assertTrue($repository->replaceEmailChangeReservation($reserved, $released));
        self::assertTrue($repository->replaceEmailChangeConfirmation($reserved, $promoted));
        self::assertSame([
            ['account_user_email_claim', ['email' => 'next@example.test', 'user_id' => self::ID]],
            ['account_user_email_claim', ['email' => 'owner@example.test', 'user_id' => self::ID]]
        ], $deleted);
    }

    /**
     * Keeps a concurrent email claimant authoritative and fences a same-email reissue without an update
     */
    public function testPendingEmailConflictDoesNotReleaseThePreviousClaim(): void
    {
        $user = self::pending();
        $correction = clone $user;
        $correction->correctPendingInvitationEmail(EmailAddress::fromString('Other@example.test'), self::time());

        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('executeQuery')->willReturnCallback($this->projectionSequence(
            StoredUser::state($user),
            StoredUser::state($user)
        ));
        $connection->method('transactional')->willReturnCallback(static fn(Closure $operation) => $operation());
        $connection->expects($this->once())->method('insert')->willThrowException(
            $this->createStub(UniqueConstraintViolationException::class)
        );
        $connection->expects($this->never())->method('executeStatement');
        $repository = $this->repository($connection);

        self::assertFalse($repository->replacePendingInvitationEmail($user, $correction));
        self::assertTrue($repository->replacePendingRegistration($user, clone $user));
    }

    /**
     * Requires both expected and new Role IDs to remain current
     */
    public function testRoleAssignmentRefusesAReferenceThatLostAuthority(): void
    {
        $role = Role::define(RoleId::fromString(self::ROLE), RoleName::fromString('ROLE_TEST'), [], self::time());
        $user = self::pending();
        $assigned = clone $user;
        $assigned->assignRole($role->getId(), self::time());

        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('executeQuery')->willReturnCallback($this->projectionSequence(
            StoredUser::state($user),
            StoredUser::state($user),
            StoredUser::state($assigned)
        ));
        $connection->expects($this->once())->method('fetchOne')->with(
            $this->stringContains('JSON_CONTAINS'),
            [self::ROLE]
        )->willReturn(1);
        $connection->expects($this->once())->method('executeStatement')->with(
            $this->stringStartsWith('UPDATE account_user ')
        );
        $roles = $this->createMock(RoleRepository::class);
        $roles->method('getById')->willReturn($role);
        $roles->expects($this->exactly(2))->method('validateCurrent')->with($role)->willReturn(true, false);
        $repository = $this->repository($connection, roles: $roles);
        $removed = clone $assigned;
        $removed->removeRole($role->getId(), self::time());

        self::assertFalse($repository->replaceRoleAssignments($user, $user));
        self::assertTrue($repository->replaceRoleAssignments($user, $assigned));
        self::assertFalse($repository->replaceRoleAssignments($assigned, $removed));
        self::assertTrue($repository->hasRoleAssignment($role->getId()));
    }

    /**
     * Uses expected complete Role definitions for name-resolved creation
     */
    public function testNameResolvedCreationChecksRoleDefinitionsBeforeInserting(): void
    {
        $role = Role::define(RoleId::fromString(self::ROLE), RoleName::fromString('ROLE_TEST'), [], self::time());
        $user = self::pending();
        $user->assignRole($role->getId(), self::time());

        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('transactional')->willReturnCallback(static fn(Closure $operation) => $operation());
        $connection->expects($this->exactly(2))->method('insert');
        $roles = $this->createMock(RoleRepository::class);
        $roles->expects($this->exactly(2))->method('validateCurrent')->with($role)->willReturn(false, true);
        $repository = $this->repository($connection, roles: $roles);

        self::assertFalse($repository->addWithRoleAssignments($user, []));
        self::assertFalse($repository->addWithRoleAssignments($user, [$role]));
        self::assertTrue($repository->addWithRoleAssignments($user, [$role]));
    }

    /**
     * Refuses to add a User with a removed Role reference
     */
    public function testCreationCannotPersistAMissingRole(): void
    {
        $user = self::pending();
        $user->assignRole(RoleId::fromString(self::ROLE), self::time());

        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->expects($this->never())->method('insert');
        $this->expectException(DomainException::class);

        $this->repository($connection)->add($user);
    }

    /**
     * Reports the claim collision without disclosing the stored address
     */
    public function testDuplicateClaimDoesNotBecomeAUserInsertSuccess(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('transactional')->willReturnCallback(static fn(Closure $operation) => $operation());
        $duplicate = $this->createStub(UniqueConstraintViolationException::class);
        $connection->method('insert')->willReturnCallback(static function (string $table) use ($duplicate): int {
            if ($table === 'account_user_email_claim') {
                throw $duplicate;
            }

            return 1;
        });
        $this->expectException(DuplicateEmailException::class);
        $this->expectExceptionMessage('The email is already claimed.');

        $this->repository($connection)->add(self::pending());
    }

    /**
     * Builds the repository using only collaborators on the supplied account connection
     */
    private function repository(
        Connection&Stub $connection,
        ?RoleRepository $roles = null,
        ?PasswordResetGrantRepository $resets = null
    ): DoctrineUserRepository {
        $rows = $this->mappedManager($connection);

        return new DoctrineUserRepository(
            $connection,
            new DoctrineRefreshSessionRepository($connection, $rows),
            $roles ?? $this->createStub(RoleRepository::class),
            new PasswordResetRevocationService($resets ?? $this->createStub(PasswordResetGrantRepository::class)),
            $rows
        );
    }

    /**
     * Creates a pending synthetic identity
     */
    private static function pending(): User
    {
        return User::invite(UserId::fromString(self::ID), EmailAddress::fromString('Owner@example.test'), self::time());
    }

    /**
     * Establishes authentication authority for the synthetic identity
     */
    private static function active(): User
    {
        $user = self::pending();
        $user->activate(PasswordHash::fromString(self::HASH), self::time());

        return $user;
    }

    /**
     * Supplies a non-UTC fixture with an exact subsecond component
     */
    private static function time(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-02T07:00:00.123456-05:00');
    }
}

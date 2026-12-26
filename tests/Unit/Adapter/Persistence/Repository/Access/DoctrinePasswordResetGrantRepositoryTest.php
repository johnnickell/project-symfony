<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Persistence\Repository\Access;

use App\Adapter\Persistence\Access\GrantGeneration;
use App\Adapter\Persistence\Access\StoredPasswordResetGrant;
use App\Adapter\Persistence\Access\StoredUser;
use App\Adapter\Persistence\Mapping\Access\DoctrineGrantMapping;
use App\Adapter\Persistence\Repository\Access\DoctrineGrantRepository;
use App\Adapter\Persistence\Repository\Access\DoctrinePasswordResetGrantRepository;
use App\Adapter\Persistence\Repository\Access\DoctrineUserRepository;
use App\Adapter\Persistence\Repository\BaseRepository;
use App\Adapter\Persistence\Type\GrantValueType;
use App\Tests\Unit\Adapter\Persistence\Access\GrantFixture;
use App\Tests\Unit\Adapter\Persistence\Access\MappedAccountRows;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Result;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryClaimToken;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryFailure;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\EncryptedCredentialMaterial;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\Exception\PasswordResetGrantException;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetCredential;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrant;
use Fight\AccessControl\Domain\AccessControl\User\PasswordHash;
use Fight\AccessControl\Domain\AccessControl\User\RecoveryAuthority;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Domain\Exception\DomainException;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * Class DoctrinePasswordResetGrantRepositoryTest
 */
#[CoversClass(DoctrinePasswordResetGrantRepository::class)]
#[CoversClass(StoredPasswordResetGrant::class)]
#[CoversClass(DoctrineGrantRepository::class)]
#[CoversClass(DoctrineGrantMapping::class)]
#[UsesClass(BaseRepository::class)]
#[UsesClass(DoctrineUserRepository::class)]
#[UsesClass(StoredUser::class)]
#[UsesClass(GrantGeneration::class)]
#[UsesClass(GrantValueType::class)]
final class DoctrinePasswordResetGrantRepositoryTest extends TestCase
{
    use MappedAccountRows;

    /**
     * Builds the adapter with real mapped reads and writes over the supplied connection
     */
    private function repository(Connection&Stub $connection): DoctrinePasswordResetGrantRepository
    {
        return new DoctrinePasswordResetGrantRepository($this->mappedManager($connection, grants: true));
    }

    /**
     * Restores independent counters, digest, and full attempt evidence with UTC microseconds
     */
    public function testLookupRestoresStoredClaimAndHistory(): void
    {
        $user = self::user();
        $grant = self::issue($user);
        $token = CredentialDeliveryClaimToken::generate();
        $at = self::at();
        $claimed = $grant->claimDelivery($token, $at, $at->modify('+20 seconds'));
        $retry = $claimed->failDelivery(
            $token,
            $at->modify('+1 second'),
            CredentialDeliveryFailure::RETRYABLE_PROVIDER
        );
        $leased = $retry->claimDelivery($token, $at->modify('+61 seconds'), $at->modify('+90 seconds'));
        $revoked = $leased->revoke($at->modify('+62 seconds'));
        $connection = $this->createStub(Connection::class);
        $states = [
            self::grantRow($leased, ['canonical_revision' => '7', 'authentication_version' => '41']),
            StoredPasswordResetGrant::state($revoked)
        ];
        $connection->method('executeQuery')->willReturnCallback(function (string $sql) use (&$states): Result {
            $state = array_shift($states);

            return $state === null ? $this->scalarResult() : $this->projectedResult($sql, ['generation' => 1] + $state);
        });
        $repository = $this->repository($connection);

        $current = $repository->getById($grant->getId());
        self::assertSame(41, $current?->getAuthority()->getAuthenticationVersion());
        self::assertSame(7, $current->getAuthority()->getCanonicalEmailRevision());
        self::assertSame(3, $current->getRevision());
        self::assertTrue($current->matchesCredential(PasswordResetCredential::fromString('synthetic-reset')));
        $delivery = $current->getDelivery();
        self::assertSame('234567', $delivery->getLastAttemptAt()?->format('u'));
        self::assertSame('cipher fixture', $delivery->materialForClaim($token, $at->modify('+62 seconds'))->reveal());
        self::assertEquals($at->modify('+90 seconds'), $delivery->getLeaseUntil());
        self::assertEquals($at->modify('+1 second'), $delivery->getLastOutcomeAt());
        self::assertSame(CredentialDeliveryFailure::RETRYABLE_PROVIDER, $delivery->getLastFailure());
        self::assertSame(2, $delivery->getAttemptCount());
        $historical = $repository->getByDeliveryId($delivery->getId());
        self::assertEquals($at->modify('+62 seconds'), $historical?->getRevokedAt());
        self::assertFalse($historical->getDelivery()->hasRecoverableMaterial());
        self::assertNull($repository->getLatestByUserId($user->getId()));
    }

    /**
     * Rejects a digest the installed aggregate would not accept on construction
     */
    public function testInvalidStoredDigestFailsClosed(): void
    {
        $grant = self::issue(self::user());
        $connection = $this->createStub(Connection::class);
        $row = ['credential_hash' => str_repeat('z', 64)] + StoredPasswordResetGrant::state($grant);
        $connection->method('executeQuery')->willReturnCallback($this->projectionSequence($row));
        $this->expectException(PasswordResetGrantException::class);
        $this->repository($connection)->getById($grant->getId());
    }

    /**
     * Maps advisory work without delivery material or destination
     */
    public function testDiscoveryReturnsOnlySafeWork(): void
    {
        $grant = self::issue(self::user());
        $at = self::at();
        $connection = $this->createStub(Connection::class);
        $owner = $grant->getUserId()->toString();
        $delivery = $grant->getDelivery()->getId()->toString();
        $connection->method('executeQuery')->willReturn(
            $this->discoveryResult($owner, $delivery, false),
            $this->discoveryResult($owner, $delivery, true)
        );
        $repository = $this->repository($connection);
        [$due] = $repository->findDue($at, 1);
        [$expired] = $repository->findExpired($at, 100);

        self::assertSame('password_reset', $due->getPurpose());
        self::assertEquals($grant->getDelivery()->getId(), $due->getDeliveryId());
        self::assertSame(3, $due->getRevision());
        self::assertEquals($at, $due->getDueAt());
        self::assertSame(CredentialDeliveryStatus::CLAIMED, $expired->getStatus());
        self::assertEquals($at, $expired->getExpiresAt());
        self::assertSame(
            ['purpose', 'delivery_id', 'user_id', 'email_change_grant_id', 'expires_at', 'revision', 'status'],
            array_keys($expired->toArray())
        );
    }

    /**
     * Rejects unbounded requests before touching storage
     */
    #[DataProvider('invalidLimits')]
    public function testInvalidDiscoveryLimitIsRejected(string $method, int $limit): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('executeQuery');
        $repository = $this->repository($connection);
        $this->expectException(DomainException::class);
        $repository->$method(self::at(), $limit);
    }

    /**
     * Supplies invalid discovery bounds
     *
     * @return iterable<array{string, int}>
     */
    public static function invalidLimits(): iterable
    {
        yield ['findDue', 0];
        yield ['findExpired', 0];
        yield ['findExpired', 101];
    }

    /**
     * Rejects unfenced writes without starting a transaction for the caller
     */
    public function testUnfencedWriteIsRejected(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('owning account transaction');
        $repository = $this->repository($this->createStub(Connection::class));
        $repository->add(self::issue(self::user()));
    }

    /**
     * Fences User before grant and retains only hashed credential material on first issuance
     */
    public function testFirstIssuanceLocksUserBeforeGrant(): void
    {
        $user = self::user();
        $grant = self::issue($user);
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $reads = [];
        $connection->method('transactional')->willReturnCallback(static fn(callable $write): mixed => $write());
        $connection->expects($this->exactly(2))->method('executeQuery')->willReturnCallback(
            function (string $sql, array $parameters) use (&$reads, $user): Result {
                self::assertSame([$user->getId()->toString()], $parameters);
                self::assertStringEndsWith(' FOR UPDATE', $sql);
                $reads[] = str_contains($sql, 'users') ? 'user' : 'grant';

                $rows = count($reads) === 1 ? [StoredUser::state($user)] : [];

                return $this->projectedResult($sql, ...$rows);
            }
        );
        $connection->expects($this->once())->method('insert')->willReturnCallback(
            static function (string $table, array $state) use (&$reads): int {
                self::assertSame(['user', 'grant'], $reads);
                self::assertSame('password_reset_grants', $table);
                self::assertSame(hash('sha256', 'synthetic-reset'), $state['credential_hash']);
                self::assertSame('reset@example.test', $state['email']);
                self::assertNotContains('synthetic-reset', $state);

                return 1;
            }
        );

        self::assertTrue($this->repository($connection)->add($grant));
    }

    /**
     * Refuses first issuance for stale authority, an existing generation, or a duplicate digest
     */
    public function testFirstIssuanceCannotOverwriteOrReuseHistory(): void
    {
        $user = self::user();
        $grant = self::issue($user);
        $authority = new RecoveryAuthority($user->getAuthenticationVersion(), 5);
        $stale = GrantFixture::alter($grant, ['authority' => $authority]);
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('transactional')->willReturnCallback(static fn(callable $write): mixed => $write());
        $connection->expects($this->exactly(5))->method('executeQuery')->willReturnCallback($this->projectionSequence(
            StoredUser::state($user),
            StoredUser::state($user),
            StoredPasswordResetGrant::state($grant),
            StoredUser::state($user),
            false
        ));
        $connection->expects($this->once())->method('insert')->willThrowException(
            $this->createStub(UniqueConstraintViolationException::class)
        );
        $repository = $this->repository($connection);

        self::assertFalse($repository->add($stale));
        self::assertFalse($repository->add($grant));
        self::assertFalse($repository->add($grant));
    }

    /**
     * Appends new authority only after comparing the complete terminal predecessor
     */
    public function testTerminalAppendFencesBothAuthorityCounters(): void
    {
        $user = self::user();
        $current = self::issue($user)->consume(self::at());
        $next = self::issue($user, 'new-fixture');
        $authority = new RecoveryAuthority(88, $user->getCanonicalEmailRevision());
        $fabricated = GrantFixture::alter($current, ['authority' => $authority]);
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('executeQuery')->willReturnCallback($this->projectionSequence(
            StoredUser::state($user),
            StoredPasswordResetGrant::state($current),
            StoredUser::state($user),
            StoredPasswordResetGrant::state($current)
        ));
        $connection->method('transactional')->willReturnCallback(static fn(callable $write): mixed => $write());
        $connection->expects($this->once())->method('insert')->willReturn(1);
        $connection->expects($this->never())->method('executeStatement');
        $repository = $this->repository($connection);

        self::assertFalse($repository->appendAfterTerminal($fabricated, $next));
        self::assertTrue($repository->appendAfterTerminal($current, $next));
    }

    /**
     * Rejects an absent User and a successor for a different identity before any write
     */
    public function testGenerationWritesCannotCrossTheUserFence(): void
    {
        $user = self::user();
        $current = self::issue($user);
        $revoked = $current->revoke(self::at());
        $other = self::issue(self::user());
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('executeQuery')->willReturnCallback($this->projectionSequence(
            false,
            StoredUser::state($user),
            StoredUser::state($user)
        ));
        $connection->expects($this->never())->method('insert');
        $connection->expects($this->never())->method('executeStatement');
        $repository = $this->repository($connection);

        self::assertFalse($repository->replace($current, $revoked));
        self::assertFalse($repository->appendAfterTerminal($revoked, $other));
        self::assertFalse($repository->replaceWithSuccessor($current, $revoked, $other));
    }

    /**
     * Refuses to append while the replacement still carries issued authority
     */
    public function testReplacementCannotAppendAfterClaimWithoutTerminalizing(): void
    {
        $user = self::user();
        $grant = self::issue($user);
        $at = self::at();
        $claimed = $grant->claimDelivery(CredentialDeliveryClaimToken::generate(), $at, $at->modify('+10 seconds'));
        $connection = $this->writer($user, $grant);
        $connection->expects($this->never())->method('transactional');

        self::assertFalse($this->repository($connection)->replaceWithSuccessor(
            $grant,
            $claimed,
            self::issue($user, 'fresh-fixture')
        ));
    }

    /**
     * Stages both successor writes under a savepoint, letting collision roll back the predecessor
     */
    #[DataProvider('collisionModes')]
    public function testReplacementAndAppendAreOneOperation(bool $collision): void
    {
        $user = self::user();
        $grant = self::issue($user);
        $next = self::issue($user, 'fresh-fixture');
        $terminal = $grant->revoke(self::at());
        $connection = $this->writer($user, $grant);
        $connection->expects($this->once())->method('transactional')->willReturnCallback(
            static fn(callable $writes): mixed => $writes()
        );
        $this->expectTerminalWrites($connection, 'password_reset_grants', $grant);
        $write = $connection->expects($this->once())->method('insert');
        if ($collision) {
            $write->willThrowException($this->createStub(UniqueConstraintViolationException::class));
        } else {
            $write->willReturn(1);
        }

        self::assertSame(!$collision, $this->repository($connection)->replaceWithSuccessor(
            $grant,
            $terminal,
            $next
        ));
    }

    /**
     * Supplies both unique-index outcomes for the atomic replacement
     *
     * @return iterable<array{bool}>
     */
    public static function collisionModes(): iterable
    {
        yield 'fresh digest' => [false];
        yield 'historical digest' => [true];
    }

    /**
     * Validates every proposed delivery transition by replay on the authoritative state
     */
    #[DataProvider('transitions')]
    public function testReplacementWritesOnlyValidSuccessors(
        User $user,
        PasswordResetGrant $stored,
        PasswordResetGrant $expected,
        PasswordResetGrant $next,
        bool $accepted
    ): void {
        $connection = $this->writer($user, $stored);
        $connection->expects($accepted ? $this->once() : $this->never())->method('transactional')
            ->willReturnCallback(static fn(callable $writes): mixed => $writes());
        $connection->expects($accepted ? $this->exactly(2) : $this->never())->method('executeStatement')->willReturn(1);
        $repository = $this->repository($connection);

        self::assertSame($accepted, $repository->replace($expected, $next));
    }

    /**
     * Supplies legitimate and fabricated grant and delivery states
     *
     * @return iterable<array{User, PasswordResetGrant, PasswordResetGrant, PasswordResetGrant, bool}>
     */
    public static function transitions(): iterable
    {
        $at = self::at();
        $user = self::user();
        $disabled = clone $user;
        $disabled->disable($at);

        $grant = self::issue($user);
        $token = CredentialDeliveryClaimToken::generate();
        $claimed = $grant->claimDelivery($token, $at, $at->modify('+90 seconds'));
        $outcomeAt = $at->modify('+1 second');
        $confirmed = $claimed->confirmDelivery($token, $outcomeAt);
        $permanent = $claimed->failDeliveryPermanently($token, $outcomeAt);
        $failed = $claimed->failDelivery($token, $outcomeAt, CredentialDeliveryFailure::RETRYABLE_PROVIDER);
        $short = self::issue($user, lifetime: '+15 seconds')->claimDelivery($token, $at, $at->modify('+10 seconds'));
        $noTimeToRetry = $short->failDelivery($token, $outcomeAt, CredentialDeliveryFailure::UNEXPECTED_PROVIDER);
        $revoked = $claimed->revoke($at);
        yield 'claim' => [$user, $grant, $grant, $claimed, true];
        yield 'consumption' => [$user, $grant, $grant, $grant->consume($at), true];
        yield 'confirmation' => [$user, $claimed, $claimed, $confirmed, true];
        yield 'permanent failure' => [$user, $claimed, $claimed, $permanent, true];
        yield 'retry backoff' => [$user, $claimed, $claimed, $failed, true];
        yield 'expiring backoff' => [$user, $short, $short, $noTimeToRetry, true];
        yield 'manual retry' => [$user, $failed, $failed, $failed->requestDeliveryRetry(), true];
        yield 'direct expiry despite inactive User' => [
            $disabled, $claimed, $claimed, $claimed->expireDeliveryAt($grant->getExpiresAt()), true
        ];
        yield 'cancellation despite inactive User' => [$disabled, $claimed, $claimed, $revoked, true];
        yield 'material cleanup despite inactive User' => [
            $disabled, $claimed, $claimed, $claimed->invalidateDelivery(), true
        ];
        yield 'inactive claim' => [$disabled, $grant, $grant, $claimed, false];
        yield 'inactive outcome' => [$disabled, $claimed, $claimed, $confirmed, false];
        yield 'stale claim' => [$user, $claimed, $grant, $claimed, false];
        $authority = new RecoveryAuthority($user->getAuthenticationVersion(), 6);
        yield 'changed predecessor counter' => [
            $user, $claimed, GrantFixture::alter($claimed, ['authority' => $authority]), $confirmed, false
        ];
        $fabricated = GrantFixture::alter($claimed->getDelivery(), [
            'encryptedMaterial' => EncryptedCredentialMaterial::fromString('not-the-claim')
        ]);
        yield 'changed successor ciphertext' => [
            $user, $grant, $grant, GrantFixture::alter($claimed, ['delivery' => $fabricated]), false
        ];
        $late = GrantFixture::alter($confirmed->getDelivery(), ['lastOutcomeAt' => $at->modify('+2 minutes')]);
        yield 'fabricated lease outcome' => [
            $user, $claimed, $claimed, GrantFixture::alter($confirmed, ['delivery' => $late]), false
        ];
        yield 'insufficient claim' => [
            $user, $grant, $grant, GrantFixture::alter($confirmed, ['revision' => 1]), false
        ];
        yield 'published revision cannot be reused' => [$user, $claimed, $claimed, $claimed, false];
        yield 'terminal authority cannot resume' => [$user, $revoked, $revoked, $confirmed, false];
    }

    /**
     * Builds a fenced connection observing the exact persisted owner and latest grant
     */
    private function writer(User $user, PasswordResetGrant $grant): MockObject&Connection
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('executeQuery')->willReturnCallback($this->projectionSequence(
            StoredUser::state($user),
            StoredPasswordResetGrant::state($grant)
        ));

        return $connection;
    }

    /**
     * Creates an active synthetic account
     */
    private static function user(): User
    {
        $user = User::invite(UserId::generate(), EmailAddress::fromString('Reset@Example.TEST'), self::at());
        $user->activate(PasswordHash::fromString('$2y$10$'.str_repeat('x', 53)), self::at());

        return $user;
    }

    /**
     * Creates an issued grant at the fixture instant
     */
    private static function issue(
        User $user,
        string $credential = 'synthetic-reset',
        string $lifetime = '+5 minutes'
    ): PasswordResetGrant {
        return PasswordResetGrant::issue(
            $user->getId(),
            PasswordResetCredential::fromString($credential),
            self::at(),
            self::at()->modify($lifetime),
            $user->getEmail(),
            'cipher fixture',
            $user->getRecoveryAuthority()
        );
    }

    /**
     * Builds storage data with controlled fixture overrides
     *
     * @param PasswordResetGrant             $grant     Original generation.
     * @param array<string, int|string|null> $overrides Proposed replacements.
     *
     * @return array<string, int|string|null>
     */
    private static function grantRow(PasswordResetGrant $grant, array $overrides): array
    {
        return $overrides + StoredPasswordResetGrant::state($grant);
    }

    /**
     * Returns a non-UTC issue instant with microseconds
     */
    private static function at(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-02T07:00:00.234567-05:00');
    }
}

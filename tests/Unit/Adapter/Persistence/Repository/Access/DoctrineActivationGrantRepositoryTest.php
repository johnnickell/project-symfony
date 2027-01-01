<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Persistence\Repository\Access;

use App\Adapter\Persistence\Access\ActivationGrantRow;
use App\Adapter\Persistence\Access\GrantGeneration;
use App\Adapter\Persistence\Access\StoredUser;
use App\Adapter\Persistence\Mapping\Access\DoctrineGrantMapping;
use App\Adapter\Persistence\Repository\Access\DoctrineActivationGrantRepository;
use App\Adapter\Persistence\Repository\Access\DoctrineGrantRepository;
use App\Adapter\Persistence\Repository\Access\DoctrineUserRepository;
use App\Adapter\Persistence\Repository\BaseRepository;
use App\Adapter\Persistence\Type\GrantValueType;
use App\Tests\Unit\Adapter\Persistence\Access\GrantFixture;
use App\Tests\Unit\Adapter\Persistence\Access\MappedAccountRows;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Result;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationCredential;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrant;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationOrigin;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryClaimToken;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryFailure;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\User\PasswordHash;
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
use ValueError;

/**
 * Class DoctrineActivationGrantRepositoryTest
 */
#[CoversClass(DoctrineActivationGrantRepository::class)]
#[CoversClass(ActivationGrantRow::class)]
#[CoversClass(GrantGeneration::class)]
#[CoversClass(DoctrineGrantMapping::class)]
#[CoversClass(GrantValueType::class)]
#[CoversClass(DoctrineGrantRepository::class)]
#[UsesClass(BaseRepository::class)]
#[UsesClass(DoctrineUserRepository::class)]
#[UsesClass(StoredUser::class)]
final class DoctrineActivationGrantRepositoryTest extends TestCase
{
    use MappedAccountRows;

    /**
     * Builds the adapter with real mapped reads and writes over the supplied connection
     */
    private function repository(Connection&Stub $connection): DoctrineActivationGrantRepository
    {
        return new DoctrineActivationGrantRepository($this->mappedManager($connection, grants: true));
    }

    /**
     * Restores immutable origin even when the historical delivery no longer has material
     */
    public function testReadsClaimAndTerminalHistoryWithOrigin(): void
    {
        $user = self::user();
        $grant = self::issue($user, origin: ActivationOrigin::REGISTRATION);
        $token = CredentialDeliveryClaimToken::generate();
        $at = self::at();
        $claimed = $grant->claimDelivery($token, $at, $at->modify('+10 seconds'));
        $delivered = $claimed->confirmDelivery($token, $at->modify('+1 second'));
        $consumed = $delivered->consume($at->modify('+2 seconds'));
        $connection = $this->createStub(Connection::class);
        $states = [ActivationGrantRow::toDatabaseRow($claimed), ActivationGrantRow::toDatabaseRow($consumed)];
        $connection->method('executeQuery')->willReturnCallback(function (string $sql) use (&$states): Result {
            $state = array_shift($states);

            return $state === null ? $this->scalarResult() : $this->projectedResult($sql, ['generation' => 1] + $state);
        });
        $repository = $this->repository($connection);

        $loaded = $repository->getLatestByUserId($user->getId());
        self::assertNotNull($loaded);
        self::assertEquals($at, $loaded->getDelivery()->getClaimedAt());
        self::assertSame('synthetic ciphertext', $loaded->getDelivery()->materialForClaim($token, $at)->reveal());
        $history = $repository->getByDeliveryId($grant->getDelivery()->getId());
        self::assertNotNull($history);
        self::assertSame(ActivationOrigin::REGISTRATION, $history->getOrigin());
        self::assertEquals($at->modify('+2 seconds'), $history->getConsumedAt());
        self::assertFalse($history->getDelivery()->hasRecoverableMaterial());
        self::assertNull($repository->getById($grant->getId()));
    }

    /**
     * Rejects an origin outside the released enumeration rather than inferring a fallback
     */
    public function testUnsupportedOriginFailsClosed(): void
    {
        $grant = self::issue(self::user());
        $connection = $this->createStub(Connection::class);
        $connection->method('executeQuery')->willReturnCallback(
            $this->projectionSequence(['origin' => 'unknown'] + ActivationGrantRow::toDatabaseRow($grant))
        );
        $this->expectException(ValueError::class);
        $this->repository($connection)->getById($grant->getId());
    }

    /**
     * Returns both forms of advisory work without credentials or destination
     */
    public function testDiscoveryOnlyReturnsWorkIdentity(): void
    {
        $grant = self::issue(self::user());
        $connection = $this->createStub(Connection::class);
        $owner = $grant->getUserId()->toString();
        $delivery = $grant->getDelivery()->getId()->toString();
        $connection->method('executeQuery')->willReturn(
            $this->discoveryResult($owner, $delivery, false),
            $this->discoveryResult($owner, $delivery, true)
        );
        $repository = $this->repository($connection);
        [$due] = $repository->findDue(self::at(), 1);
        [$expiry] = $repository->findExpired(self::at(), 100);

        self::assertSame('activation', $due->getPurpose());
        self::assertEquals($grant->getDelivery()->getId(), $due->getDeliveryId());
        self::assertEquals(self::at(), $due->getDueAt());
        self::assertSame(3, $expiry->getRevision());
        self::assertSame(CredentialDeliveryStatus::CLAIMED, $expiry->getStatus());
        self::assertSame(
            ['purpose', 'delivery_id', 'user_id', 'email_change_grant_id', 'expires_at', 'revision', 'status'],
            array_keys($expiry->toArray())
        );
    }

    /**
     * Rejects invalid limits before querying storage
     */
    #[DataProvider('invalidLimits')]
    public function testDiscoveryRejectsInvalidLimits(string $method, int $limit): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('executeQuery');
        $repository = $this->repository($connection);
        $this->expectException(DomainException::class);
        $repository->$method(self::at(), $limit);
    }

    /**
     * Supplies invalid batch sizes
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
     * Rejects an unfenced write without opening a transaction for the caller
     */
    public function testWriteRequiresAccountTransaction(): void
    {
        $repository = $this->repository($this->createStub(Connection::class));
        $this->expectException(LogicException::class);
        $repository->add(self::issue(self::user()));
    }

    /**
     * Locks User before the first generation and records only the digest and protected material
     */
    public function testFirstIssuanceLocksUserBeforeGrant(): void
    {
        $user = self::user();
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $queries = [];
        $connection->method('transactional')->willReturnCallback(static fn(callable $write): mixed => $write());
        $connection->expects($this->exactly(2))->method('executeQuery')->willReturnCallback(
            function (string $sql, array $parameters) use ($user, &$queries): Result {
                self::assertSame([$user->getId()->toString()], $parameters);
                self::assertStringEndsWith(' FOR UPDATE', $sql);
                $queries[] = str_contains($sql, 'users') ? 'user' : 'grant';

                $rows = count($queries) === 1 ? [StoredUser::state($user)] : [];

                return $this->projectedResult($sql, ...$rows);
            }
        );
        $connection->expects($this->once())->method('insert')->willReturnCallback(
            static function (string $table, array $row) use (&$queries): int {
                self::assertSame(['user', 'grant'], $queries);
                self::assertSame('activation_grants', $table);
                self::assertSame('private_invitation', $row['origin']);
                self::assertSame('invite@example.test', $row['email']);
                self::assertSame(hash('sha256', 'synthetic-invite'), $row['credential_hash']);
                self::assertNotContains('synthetic-invite', $row);

                return 1;
            }
        );

        self::assertTrue($this->repository($connection)->add(self::issue($user)));
    }

    /**
     * Preserves the current generation and refuses historical identity collisions on append
     */
    public function testAppendRequiresTerminalHistoryAndFreshIdentity(): void
    {
        $user = self::user();
        $grant = self::issue($user);
        $new = self::issue($user, 'new-fixture');
        $current = $this->writer($user, $grant);
        $current->expects($this->never())->method('insert');
        $repository = $this->repository($current);
        self::assertFalse($repository->add($new));
        self::assertFalse($repository->addSuccessor($new));

        $terminal = $this->writer($user, $grant->revoke(self::at()));
        $terminal->method('transactional')->willReturnCallback(static fn(callable $write): mixed => $write());
        $terminal->expects($this->exactly(2))->method('insert')->willReturnOnConsecutiveCalls(
            $this->throwException($this->createStub(UniqueConstraintViolationException::class)),
            1
        );
        $repository = $this->repository($terminal);
        self::assertFalse($repository->addSuccessor($grant));
        self::assertTrue($repository->addSuccessor($new));
    }

    /**
     * Rejects absent or wrong owner before attempting a generation write
     */
    public function testWritesCannotCrossUserFence(): void
    {
        $user = self::user();
        $grant = self::issue($user);
        $revoked = $grant->revoke(self::at());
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

        self::assertFalse($repository->replace($grant, $revoked));
        self::assertFalse($repository->addSuccessor(self::issue(self::user())));
        self::assertFalse($repository->replaceWithSuccessor($grant, $revoked, self::issue(self::user())));
    }

    /**
     * Refuses to append without terminalizing the issued predecessor
     */
    public function testReplacementRequiresTerminalPredecessor(): void
    {
        $user = self::user();
        $current = self::issue($user);
        $connection = $this->writer($user, $current);
        $connection->expects($this->never())->method('transactional');
        self::assertFalse($this->repository($connection)->replaceWithSuccessor(
            $current,
            $current->expireDeliveryAt($current->getExpiresAt()),
            self::issue($user, 'new-fixture')
        ));
    }

    /**
     * Stages both writes in one savepoint without rewriting predecessor origin
     */
    #[DataProvider('collisionModes')]
    public function testResendStagesTerminalizationAndAppendTogether(bool $collision): void
    {
        $user = self::user();
        $grant = self::issue($user);
        $connection = $this->writer($user, $grant);
        $connection->expects($this->once())->method('transactional')->willReturnCallback(
            static fn(callable $writes): mixed => $writes()
        );
        $this->expectTerminalWrites($connection, 'activation_grants', $grant);
        $insert = $connection->expects($this->once())->method('insert');
        if ($collision) {
            $insert->willThrowException($this->createStub(UniqueConstraintViolationException::class));
        } else {
            $insert->willReturn(1);
        }

        self::assertSame(!$collision, $this->repository($connection)->replaceWithSuccessor(
            $grant,
            $grant->revoke(self::at()),
            self::issue($user, 'new-fixture')
        ));
    }

    /**
     * A bootstrap replacement checks live time after acquiring the table write mode
     */
    #[DataProvider('bootstrapReplacementCases')]
    public function testBootstrapReplacementRequiresMarkerAndLiveExpiry(bool $marked, bool $unexpired): void
    {
        $user = self::user();
        $predecessor = self::issue($user, bootstrap: true);
        $successor = self::issue($user, 'different-fixture', bootstrap: $marked);
        $connection = $this->writer($user, $predecessor);
        $statements = 0;
        $connection->expects($this->never())->method('fetchOne');
        $writes = !$marked ? 0 : ($unexpired ? 3 : 2);
        $connection->expects($this->exactly($writes))->method('executeStatement')->willReturnCallback(
            static function (string $sql, array $params = []) use (&$statements, $predecessor, $unexpired): int {
                if (++$statements === 1) {
                    self::assertSame('LOCK TABLE activation_grants IN ROW EXCLUSIVE MODE', $sql);

                    return 0;
                }

                self::assertStringStartsWith('UPDATE activation_grants', $sql);
                if ($statements === 2) {
                    self::assertStringContainsString('expires_at > (clock_timestamp()', $sql);
                    self::assertSame($predecessor->getDelivery()->getId()->toString(), $params['delivery_id']);
                    self::assertNull($params['ciphertext']);

                    return (int) $unexpired;
                }

                return 1;
            }
        );
        $connection->method('transactional')->willReturnCallback(static fn(callable $write): mixed => $write());
        $connection->expects($marked && $unexpired ? $this->once() : $this->never())->method('insert')->with(
            'activation_grants',
            self::callback(static fn(array $row): bool => $row['bootstrap'] === 1)
        )->willReturn(1);
        self::assertSame($marked && $unexpired, $this->repository($connection)->replaceWithSuccessor(
            $predecessor,
            $predecessor->revoke(self::at()),
            $successor
        ));
    }

    /**
     * Exercises the documented bootstrap replacement boundaries
     *
     * @return iterable<array{bool, bool}>
     */
    public static function bootstrapReplacementCases(): iterable
    {
        yield 'marker removed' => [false, true];
        yield 'expired at write' => [true, false];
        yield 'same marker and unexpired' => [true, true];
    }

    /**
     * Retries a marked generation only if the delivery update passes the live expiry predicate
     */
    #[DataProvider('bootstrapRetryCases')]
    public function testBootstrapRetryRequiresLiveExpiry(bool $unexpired): void
    {
        $user = self::user();
        $grant = self::issue($user, bootstrap: true);
        $at = self::at();
        $token = CredentialDeliveryClaimToken::generate();
        $failed = $grant->claimDelivery($token, $at, $at->modify('+10 seconds'))
            ->failDelivery($token, $at->modify('+1 second'), CredentialDeliveryFailure::RETRYABLE_PROVIDER);
        $retry = $failed->requestDeliveryRetry();
        $connection = $this->writer($user, $failed);
        $connection->expects($this->never())->method('insert');
        $connection->expects($this->once())->method('transactional')->willReturnCallback(
            static fn(callable $write): mixed => $write()
        );
        $statements = 0;
        $connection->expects($this->exactly($unexpired ? 3 : 2))->method('executeStatement')->willReturnCallback(
            static function (string $sql, array $params = []) use (&$statements, $retry, $unexpired): int {
                if (++$statements === 1) {
                    self::assertSame('LOCK TABLE activation_grants IN ROW EXCLUSIVE MODE', $sql);

                    return 0;
                }

                self::assertStringStartsWith('UPDATE activation_grants ', $sql);
                if ($statements === 2) {
                    self::assertStringContainsString('expires_at > (clock_timestamp()', $sql);
                    self::assertSame($retry->getDelivery()->getId()->toString(), $params['delivery_id']);
                    self::assertSame('pending', $params['status']);

                    return (int) $unexpired;
                }

                $fields = self::writtenColumns($sql, $params);
                self::assertSame($retry->getId()->toString(), $fields['id']);
                self::assertSame($retry->getRevision(), $fields['revision']);

                return 1;
            }
        );

        self::assertSame($unexpired, $this->repository($connection)->replace($failed, $retry));
    }

    /**
     * Exercises both outcomes of the live expiry predicate
     *
     * @return iterable<array{bool}>
     */
    public static function bootstrapRetryCases(): iterable
    {
        yield 'expired at write' => [false];
        yield 'unexpired at write' => [true];
    }

    /**
     * Supplies savepoint success and collision
     *
     * @return iterable<array{bool}>
     */
    public static function collisionModes(): iterable
    {
        yield 'fresh' => [false];
        yield 'collision' => [true];
    }

    /**
     * Writes only exact authoritative domain transitions
     */
    #[DataProvider('transitions')]
    public function testTransitionFences(
        User $owner,
        ActivationGrant $stored,
        ActivationGrant $expected,
        ActivationGrant $next,
        bool $accepted
    ): void {
        $connection = $this->writer($owner, $stored);
        $connection->expects($accepted ? $this->once() : $this->never())->method('transactional')
            ->willReturnCallback(static fn(callable $writes): mixed => $writes());
        $connection->expects($accepted ? $this->exactly(2) : $this->never())->method('executeStatement')->willReturn(1);
        self::assertSame($accepted, $this->repository($connection)->replace($expected, $next));
    }

    /**
     * Supplies both legitimate revisions and stale or fabricated operands
     *
     * @return iterable<array{User, ActivationGrant, ActivationGrant, ActivationGrant, bool}>
     */
    public static function transitions(): iterable
    {
        $user = self::user();
        $at = self::at();
        $active = clone $user;
        $active->activate(PasswordHash::fromString('$2y$10$'.str_repeat('x', 53)), $at);

        $corrected = clone $user;
        $corrected->correctPendingInvitationEmail(EmailAddress::fromString('corrected@example.test'), $at);

        $grant = self::issue($user);
        $token = CredentialDeliveryClaimToken::generate();
        $claim = $grant->claimDelivery($token, $at, $at->modify('+10 seconds'));
        $outcome = $at->modify('+1 second');
        $confirm = $claim->confirmDelivery($token, $outcome);
        $fail = $claim->failDelivery($token, $outcome, CredentialDeliveryFailure::RETRYABLE_PROVIDER);
        $short = self::issue($user, lifetime: '+15 seconds')->claimDelivery($token, $at, $at->modify('+10 seconds'));
        $retryExpires = $short->failDelivery($token, $outcome, CredentialDeliveryFailure::RETRYABLE_PROVIDER);
        $revoked = $grant->revoke($at);

        yield 'claim' => [$user, $grant, $grant, $claim, true];
        yield 'consume after activation' => [$active, $grant, $grant, $grant->consume($at), true];
        yield 'consume before activation' => [$user, $grant, $grant, $grant->consume($at), false];
        yield 'consume after earlier activation' => [$active, $grant, $grant, $grant->consume($outcome), false];
        yield 'confirm' => [$user, $claim, $claim, $confirm, true];
        yield 'permanent' => [$user, $claim, $claim, $claim->failDeliveryPermanently($token, $outcome), true];
        yield 'backoff' => [$user, $claim, $claim, $fail, true];
        yield 'backoff reaches expiry' => [$user, $short, $short, $retryExpires, true];
        yield 'manual retry' => [$user, $fail, $fail, $fail->requestDeliveryRetry(), true];
        $bootstrap = self::issue($user, bootstrap: true);
        yield 'bootstrap claim' => [
            $user, $bootstrap, $bootstrap, $bootstrap->claimDelivery($token, $at, $at->modify('+10 seconds')), true
        ];
        yield 'expiry independent of owner eligibility' => [
            $active, $claim, $claim, $claim->expireDeliveryAt($grant->getExpiresAt()), true
        ];
        yield 'cleanup after email change' => [$corrected, $grant, $grant, $revoked, true];
        yield 'active owner cannot claim' => [$active, $grant, $grant, $claim, false];
        yield 'corrected owner cannot confirm old delivery' => [$corrected, $claim, $claim, $confirm, false];
        yield 'terminal cannot transition' => [$user, $revoked, $revoked, $claim, false];
        yield 'wrong predecessor origin' => [
            $user, $grant, GrantFixture::alter($grant, ['origin' => ActivationOrigin::REGISTRATION]), $claim, false
        ];
        yield 'wrong successor origin' => [
            $user, $grant, $grant, GrantFixture::alter($claim, ['origin' => ActivationOrigin::REGISTRATION]), false
        ];
        yield 'stale claim' => [$user, $claim, $grant, $claim, false];
        $late = GrantFixture::alter($confirm->getDelivery(), ['lastOutcomeAt' => $at->modify('+11 seconds')]);
        yield 'confirm beyond lease' => [
            $user, $claim, $claim, GrantFixture::alter($confirm, ['delivery' => $late]), false
        ];
        yield 'confirmation before claim' => [
            $user, $grant, $grant, GrantFixture::alter($confirm, ['revision' => 1]), false
        ];
        $invalidated = GrantFixture::alter($confirm->getDelivery(), [
            'status' => CredentialDeliveryStatus::INVALIDATED
        ]);
        yield 'invalidation without terminal authority' => [
            $user, $claim, $claim, GrantFixture::alter($confirm, ['delivery' => $invalidated]), false
        ];
        yield 'invented retry without failure' => [
            $user, $grant, $grant, GrantFixture::alter($grant, ['revision' => 1]), false
        ];
    }

    /**
     * Presents the stored owner and current generation to a transaction writer
     */
    private function writer(User $user, ActivationGrant $grant): MockObject&Connection
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('executeQuery')->willReturnCallback($this->projectionSequence(
            StoredUser::state($user),
            ActivationGrantRow::toDatabaseRow($grant),
            StoredUser::state($user),
            ActivationGrantRow::toDatabaseRow($grant)
        ));

        return $connection;
    }

    /**
     * Creates a pending synthetic identity
     */
    private static function user(): User
    {
        return User::invite(UserId::generate(), EmailAddress::fromString('Invite@Example.TEST'), self::at());
    }

    /**
     * Creates fresh activation authority
     */
    private static function issue(
        User $user,
        string $credential = 'synthetic-invite',
        string $lifetime = '+5 minutes',
        ActivationOrigin $origin = ActivationOrigin::PRIVATE_INVITATION,
        bool $bootstrap = false
    ): ActivationGrant {
        return ActivationGrant::issue(
            $origin,
            $user->getId(),
            ActivationCredential::fromString($credential),
            self::at(),
            self::at()->modify($lifetime),
            $user->getEmail(),
            'synthetic ciphertext',
            $bootstrap
        );
    }

    /**
     * Returns a non-UTC issue instant with microseconds
     */
    private static function at(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-02T07:00:00.234567-05:00');
    }
}

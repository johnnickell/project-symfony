<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Persistence\Repository\Access;

use App\Adapter\Persistence\Access\StoredRefreshSession;
use App\Adapter\Persistence\Repository\Access\DoctrineRefreshSessionRepository;
use App\Adapter\Persistence\Repository\BaseRepository;
use App\Tests\Unit\Adapter\Persistence\Access\MappedAccountRows;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Result;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshCredential;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSession;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Domain\Repository\Pagination;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * Class DoctrineRefreshSessionRepositoryTest
 *
 * Checks session mapping, transaction admission and rejected storage transitions.
 */
#[CoversClass(DoctrineRefreshSessionRepository::class)]
#[CoversClass(StoredRefreshSession::class)]
#[UsesClass(BaseRepository::class)]
final class DoctrineRefreshSessionRepositoryTest extends TestCase
{
    use MappedAccountRows;

    private const string ID = '018bcfe5-6800-7000-8000-000000000001';

    private const string USER = '018bcfe5-6800-7000-8000-000000000002';

    /**
     * Rejects insertion outside the owning account transaction
     */
    public function testRequireTransactionToStartSession(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(false);
        $connection->expects($this->never())->method('insert');
        $this->expectException(LogicException::class);

        $this->repository($connection)->addStartedSession(self::session());
    }

    /**
     * Rejects a replacement presented as a newly started session
     */
    public function testOnlyFreshSessionsCanBeInserted(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->expects($this->never())->method('insert');
        $this->expectException(LogicException::class);

        $this->repository($connection)->addStartedSession(self::session()->revoke());
    }

    /**
     * Persists only digests and preserves the exact UTC activity timestamp
     */
    public function testNewSessionIsStoredWithoutTheTransportCredential(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $writes = [];
        $connection->expects($this->exactly(2))->method('insert')->willReturnCallback(
            static function (string $table, array $columns) use (&$writes): int {
                $writes[$table] = $columns;

                return 1;
            }
        );

        $this->repository($connection)->addStartedSession(self::session());

        self::assertSame('2026-12-02 12:00:00.123456', $writes['refresh_sessions']['created_at']);
        self::assertSame(hash('sha256', str_repeat('a', 64)), $writes['refresh_sessions']['credential_digest']);
        self::assertSame([
            'digest'     => hash('sha256', str_repeat('a', 64)),
            'session_id' => self::ID
        ], $writes['refresh_digests']);
    }

    /**
     * Preserves expired-page totals without manufacturing a session
     */
    public function testEmptyPageAndActiveScanHaveDifferentBoundaries(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('executeQuery')->willReturnCallback(function (string $sql): Result {
            if (str_contains($sql, 'COUNT(')) {
                return $this->scalarResult(['sclr_0' => 2]);
            }

            return str_contains($sql, 'FOR UPDATE') ? $this->projectedResult($sql, self::row()) : $this->scalarResult();
        });
        $repository = $this->repository($connection);
        $owner = UserId::fromString(self::USER);
        $at = new DateTimeImmutable('2026-12-02T12:01:00Z');

        $page = $repository->getByUserId($owner, $at, Pagination::strict(3, 1));
        $active = $repository->getAllActiveByUserId($owner, $at);

        self::assertSame(2, $page->totalRecords());
        self::assertCount(0, $page);
        self::assertSame(self::ID, $active[0]->getId()->toString());
    }

    /**
     * Returns a valid page when a session appears after its count
     */
    public function testPageAcceptsRowsThatAppearAfterCounting(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('executeQuery')->willReturnCallback(function (string $sql): Result {
            if (str_contains($sql, 'COUNT(')) {
                return $this->scalarResult(['sclr_0' => 0]);
            }

            return $this->projectedResult($sql, self::row());
        });
        $repository = $this->repository($connection);
        $page = $repository->getByUserId(
            UserId::fromString(self::USER),
            new DateTimeImmutable('2026-12-02T12:01:00Z'),
            Pagination::strict(1, 1)
        );
        self::assertCount(1, $page);
        self::assertSame(1, $page->totalRecords());
    }

    /**
     * Rejects malformed stored credential history during an exact lookup
     */
    public function testExactLookupRejectsMalformedDigestHistory(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('executeQuery')->willReturnCallback($this->projectionSequence(
            ['used_digests' => '[17]'] + self::row()
        ));
        $this->expectException(LogicException::class);

        $this->repository($connection)->getById(RefreshSessionId::fromString(self::ID));
    }

    /**
     * Uses digest lookup and restores used credential order, not plaintext
     */
    public function testLookupsRestoreTheAuthoritativeRotation(): void
    {
        $first = self::credential('a');
        $second = self::credential('b');
        $connection = $this->createStub(Connection::class);
        $connection->method('executeQuery')->willReturnCallback(function (string $sql) use ($first, $second): Result {
            if (str_contains($sql, 'credential_digest =')) {
                return $this->scalarResult();
            }

            self::assertStringContainsString('refresh_digests', $sql);

            return $this->projectedResult($sql, [
                'credential_digest' => $second->digest(),
                'used_digests'      => json_encode([$first->digest()], JSON_THROW_ON_ERROR),
                'revision'          => 1
            ] + self::row());
        });
        $repository = $this->repository($connection);

        self::assertNull($repository->getByCredential($first));
        $current = $repository->getByUsedCredential($first);

        self::assertNotNull($current);
        self::assertTrue($current->matchesCredential($second));
        self::assertTrue($current->matchesUsedCredential($first));
    }

    /**
     * Preserves the predecessor digest when the current credential advances
     */
    public function testRotationAdvancesAndRetainsTheAuthoritativeDigest(): void
    {
        $original = self::session();
        $credential = self::credential('b');
        $rotated = $original->rotate(
            $credential,
            new DateTimeImmutable('2026-12-02T12:01:00Z'),
            new DateTimeImmutable('2026-12-02T12:10:00Z')
        );
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('executeQuery')->willReturnCallback($this->projectionSequence(self::row()));
        $connection->method('transactional')->willReturnCallback(static fn(callable $write): mixed => $write());
        $connection->expects($this->once())->method('insert')->with('refresh_digests', [
            'digest'     => $credential->digest(),
            'session_id' => self::ID
        ])->willReturn(1);
        $connection->expects($this->once())->method('executeStatement')->willReturnCallback(
            static function (string $sql, array $values): int {
                self::assertStringStartsWith('UPDATE refresh_sessions ', $sql);
                $columns = self::writtenColumns($sql, $values);
                self::assertSame(self::ID, $columns['id']);
                self::assertSame(1, $columns['revision']);
                self::assertSame([hash('sha256', str_repeat('a', 64))], json_decode($columns['used_digests'], true));

                return 1;
            }
        );

        self::assertTrue($this->repository($connection)->replace($original, $rotated));
    }

    /**
     * Revokes without inserting another credential digest
     */
    public function testRevocationDoesNotCreateADigest(): void
    {
        $original = self::session();
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('executeQuery')->willReturnCallback($this->projectionSequence(self::row()));
        $connection->expects($this->never())->method('insert');
        $connection->expects($this->once())->method('executeStatement')->willReturnCallback(
            static function (string $sql, array $values): int {
                $columns = self::writtenColumns($sql, $values);
                self::assertSame(self::ID, $columns['id']);
                self::assertSame(1, $columns['revoked']);
                self::assertSame(1, $columns['revision']);

                return 1;
            }
        );

        self::assertTrue($this->repository($connection)->replace($original, $original->revoke()));
    }

    /**
     * Rejects a stale predecessor, invalid successor and already indexed target without mutating the session
     */
    public function testInvalidReplacementsLeaveAuthorityUnchanged(): void
    {
        $original = self::session();
        $new = $original->rotate(
            self::credential('b'),
            new DateTimeImmutable('2026-12-02T12:01:00Z'),
            new DateTimeImmutable('2026-12-02T12:10:00Z')
        );
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('executeQuery')->willReturnCallback($this->projectionSequence(
            ['revision' => 1] + self::row(),
            self::row(),
            self::row()
        ));
        $connection->method('transactional')->willReturnCallback(static fn(callable $write): mixed => $write());
        $connection->expects($this->never())->method('executeStatement');
        $connection->expects($this->once())->method('insert')->willThrowException(
            $this->createStub(UniqueConstraintViolationException::class)
        );
        $repository = $this->repository($connection);

        self::assertFalse($repository->replace($original, $new));
        self::assertFalse($repository->replace($original, $original));
        self::assertFalse($repository->replace($original, $new));
    }

    /**
     * Builds the session adapter with real XML mapping over the supplied connection
     */
    private function repository(Connection&Stub $connection): DoctrineRefreshSessionRepository
    {
        return new DoctrineRefreshSessionRepository($connection, $this->mappedManager($connection));
    }

    /**
     * Creates a started session with an offset time and subsecond activity
     */
    private static function session(): RefreshSession
    {
        return RefreshSession::start(
            RefreshSessionId::fromString(self::ID),
            UserId::fromString(self::USER),
            self::credential('a'),
            new DateTimeImmutable('2026-12-02T07:00:00.123456-05:00'),
            new DateTimeImmutable('2026-12-02T12:05:00Z'),
            new DateTimeImmutable('2026-12-03T12:00:00Z'),
            3,
            true
        );
    }

    /**
     * Creates a deterministic, synthetic test value
     */
    private static function credential(string $hex): RefreshCredential
    {
        return RefreshCredential::fromString(str_repeat($hex, 64));
    }

    /**
     * Returns a driver-shaped row for an established test identity
     *
     * @return array<string, string|int>
     */
    private static function row(): array
    {
        return [
            'id'                     => self::ID,
            'user_id'                => self::USER,
            'credential_digest'      => hash('sha256', str_repeat('a', 64)),
            'used_digests'           => '[]',
            'created_at'             => '2026-12-02 12:00:00.123456',
            'last_activity_at'       => '2026-12-02 12:00:00.123456',
            'idle_expires_at'        => '2026-12-02 12:05:00.000000',
            'absolute_expires_at'    => '2026-12-03 12:00:00.000000',
            'authentication_version' => 3,
            'remembered'             => 1,
            'revision'               => 0,
            'revoked'                => 0
        ];
    }
}

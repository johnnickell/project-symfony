<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Persistence\Account;

use App\Adapter\Persistence\Account\StoredRefreshSession;
use App\Adapter\Persistence\Repository\Account\DbalRefreshSessionRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshCredential;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSession;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Domain\Repository\Pagination;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Class DbalRefreshSessionRepositoryTest
 *
 * Checks session mapping, transaction admission and rejected storage transitions.
 */
#[CoversClass(DbalRefreshSessionRepository::class)]
#[CoversClass(StoredRefreshSession::class)]
final class DbalRefreshSessionRepositoryTest extends TestCase
{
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

        new DbalRefreshSessionRepository($connection)->addStartedSession(self::session());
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

        new DbalRefreshSessionRepository($connection)->addStartedSession(self::session()->revoke());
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

        new DbalRefreshSessionRepository($connection)->addStartedSession(self::session());

        self::assertSame('2026-12-02 12:00:00.123456', $writes['account_refresh_session']['created_at']);
        self::assertSame(hash('sha256', str_repeat('a', 64)), $writes['account_refresh_session']['credential_digest']);
        self::assertSame([
            'digest'     => hash('sha256', str_repeat('a', 64)),
            'session_id' => self::ID
        ], $writes['account_refresh_digest']);
    }

    /**
     * Preserves expired-page totals without manufacturing a session
     */
    public function testEmptyPageAndActiveScanHaveDifferentBoundaries(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('fetchAllAssociative')->willReturn([['id' => null, 'total' => 2]], [self::row()]);
        $repository = new DbalRefreshSessionRepository($connection);
        $owner = UserId::fromString(self::USER);
        $at = new DateTimeImmutable('2026-12-02T12:01:00Z');

        $page = $repository->getByUserId($owner, $at, Pagination::strict(3, 1));
        $active = $repository->getAllActiveByUserId($owner, $at);

        self::assertSame(2, $page->totalRecords());
        self::assertCount(0, $page);
        self::assertSame(self::ID, $active[0]->getId()->toString());
    }

    /**
     * Maps an active result and refuses malformed stored digest history
     */
    public function testActivePageMapsRealRowsAndFailsClosedOnInvalidHistory(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn([self::row() + ['total' => 1]]);
        $connection->method('fetchAssociative')->willReturn(['used_digests' => '[17]'] + self::row());
        $repository = new DbalRefreshSessionRepository($connection);
        $page = $repository->getByUserId(
            UserId::fromString(self::USER),
            new DateTimeImmutable('2026-12-02T12:01:00Z'),
            Pagination::strict(1, 1)
        );
        self::assertCount(1, $page);
        $this->expectException(LogicException::class);

        $repository->getById(RefreshSessionId::fromString(self::ID));
    }

    /**
     * Uses digest lookup and restores used credential order, not plaintext
     */
    public function testLookupsRestoreTheAuthoritativeRotation(): void
    {
        $first = self::credential('a');
        $second = self::credential('b');
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAssociative')->willReturn(false, [
            'credential_digest' => $second->digest(),
            'used_digests'      => json_encode([$first->digest()], JSON_THROW_ON_ERROR),
            'revision'          => 1
        ] + self::row());
        $repository = new DbalRefreshSessionRepository($connection);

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
        $connection->method('fetchAssociative')->willReturn(self::row());
        $connection->expects($this->once())->method('insert')->with('account_refresh_digest', [
            'digest'     => $credential->digest(),
            'session_id' => self::ID
        ])->willReturn(1);
        $connection->expects($this->once())->method('update')->with(
            'account_refresh_session',
            $this->callback(static fn(array $columns): bool => $columns['revision'] === 1
                && json_decode($columns['used_digests'], true) === [hash('sha256', str_repeat('a', 64))]),
            ['id' => self::ID]
        )->willReturn(1);

        self::assertTrue(new DbalRefreshSessionRepository($connection)->replace($original, $rotated));
    }

    /**
     * Revokes without inserting another credential digest
     */
    public function testRevocationDoesNotCreateADigest(): void
    {
        $original = self::session();
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('fetchAssociative')->willReturn(self::row());
        $connection->expects($this->never())->method('insert');
        $connection->expects($this->once())->method('update')->with(
            'account_refresh_session',
            $this->callback(static fn(array $columns): bool => $columns['revoked'] === 1 && $columns['revision'] === 1),
            ['id' => self::ID]
        )->willReturn(1);

        self::assertTrue(new DbalRefreshSessionRepository($connection)->replace($original, $original->revoke()));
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
        $connection->method('fetchAssociative')->willReturn(['revision' => 1] + self::row(), self::row(), self::row());
        $connection->expects($this->never())->method('update');
        $connection->expects($this->once())->method('insert')->willThrowException(
            $this->createStub(UniqueConstraintViolationException::class)
        );
        $repository = new DbalRefreshSessionRepository($connection);

        self::assertFalse($repository->replace($original, $new));
        self::assertFalse($repository->replace($original, $original));
        self::assertFalse($repository->replace($original, $new));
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

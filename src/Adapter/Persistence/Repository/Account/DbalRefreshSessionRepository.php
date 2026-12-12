<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Repository\Account;

use App\Adapter\Persistence\Account\StoredRefreshSession;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshCredential;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSession;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionRepository;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Domain\Collection\ArrayList;
use Fight\Common\Domain\Repository\Pagination;
use Fight\Common\Domain\Repository\ResultSet;
use LogicException;

/**
 * Class DbalRefreshSessionRepository
 *
 * Stores complete refresh authority and its digest index on the caller's account connection.
 *
 * @phpstan-import-type SessionRow from StoredRefreshSession
 */
final readonly class DbalRefreshSessionRepository implements RefreshSessionRepository
{
    private const string ACTIVE_OWNER = <<<'SQL'
        user_id = ? AND revoked = 0 AND idle_expires_at > ? AND absolute_expires_at > ?
        SQL;

    /**
     * Constructs DbalRefreshSessionRepository
     */
    public function __construct(private Connection $connection)
    {
    }

    /**
     * Inserts a new session as part of the caller's fenced authentication-authority write
     */
    public function addStartedSession(RefreshSession $session): void
    {
        $this->requireTransaction();
        if ($session->getRevision() !== 0 || $session->isRevoked()) {
            throw new LogicException('Only a newly started refresh session can be inserted.');
        }

        $this->connection->insert('account_refresh_session', self::state($session) + [
            'id'           => $session->getId()->toString(),
            'used_digests' => '[]'
        ]);
        $this->indexDigest($session);
    }

    /**
     * @inheritDoc
     */
    public function getById(RefreshSessionId $id): ?RefreshSession
    {
        // The account database uses READ COMMITTED; a retry sees the winner without taking a session-before-User lock.
        return $this->find('SELECT * FROM account_refresh_session WHERE id = ?', [$id->toString()]);
    }

    /**
     * @inheritDoc
     */
    public function getByUserId(UserId $userId, DateTimeImmutable $at, Pagination $pagination): ResultSet
    {
        // A single statement preserves the total even when the requested page is empty.
        $predicate = self::ACTIVE_OWNER;
        $sql = <<<SQL
            WITH active AS (SELECT * FROM account_refresh_session WHERE $predicate),
            session_page AS (SELECT * FROM active ORDER BY created_at ASC, id ASC LIMIT ? OFFSET ?)
            SELECT session_page.*, totals.total FROM (SELECT COUNT(*) AS total FROM active) AS totals
            LEFT JOIN session_page ON TRUE ORDER BY session_page.created_at ASC, session_page.id ASC
            SQL;
        /** @var list<array{total: int|numeric-string, id: null}|SessionRow> $rows */
        $rows = $this->connection->fetchAllAssociative(
            $sql,
            [...self::activeParameters($userId, $at), $pagination->limit(), $pagination->offset()],
            [3 => ParameterType::INTEGER, 4 => ParameterType::INTEGER]
        );
        $records = ArrayList::of(RefreshSession::class);
        foreach ($rows as $row) {
            if ($row['id'] !== null) {
                $records->add(StoredRefreshSession::fromRow($row));
            }
        }

        return ResultSet::strict($pagination->page(), $pagination->perPage(), (int) ($rows[0]['total'] ?? 0), $records);
    }

    /**
     * @inheritDoc
     */
    public function getAllActiveByUserId(UserId $userId, DateTimeImmutable $at): array
    {
        $this->requireTransaction();
        /** @var list<SessionRow> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT * FROM account_refresh_session WHERE '.self::ACTIVE_OWNER.' ORDER BY id ASC FOR UPDATE',
            self::activeParameters($userId, $at)
        );

        return array_map(StoredRefreshSession::fromRow(...), $rows);
    }

    /**
     * @inheritDoc
     */
    public function getByCredential(RefreshCredential $refreshCredential): ?RefreshSession
    {
        return $this->findByDigest($refreshCredential, '=');
    }

    /**
     * @inheritDoc
     */
    public function getByUsedCredential(RefreshCredential $refreshCredential): ?RefreshSession
    {
        return $this->findByDigest($refreshCredential, '<>');
    }

    /**
     * @inheritDoc
     */
    public function replace(RefreshSession $expected, RefreshSession $replacement): bool
    {
        $this->requireTransaction();
        /** @var SessionRow|false $row */
        $row = $this->connection->fetchAssociative(
            'SELECT * FROM account_refresh_session WHERE id = ? FOR UPDATE',
            [$expected->getId()->toString()]
        );
        if ($row === false || self::state(StoredRefreshSession::fromRow($row)) !== self::state($expected)) {
            return false;
        }

        if (!self::isSuccessor($expected, $replacement)) {
            return false;
        }

        $history = StoredRefreshSession::history($row['used_digests']);
        if (!$replacement->isRevoked()) {
            try {
                $this->indexDigest($replacement);
            } catch (UniqueConstraintViolationException) {
                return false;
            }

            $history[] = $expected->getCredentialDigest();
        }

        $this->connection->update('account_refresh_session', self::state($replacement) + [
            'used_digests' => json_encode($history, JSON_THROW_ON_ERROR)
        ], ['id' => $expected->getId()->toString()]);

        return true;
    }

    /**
     * Validates successor state while keeping stored digest history authoritative
     */
    private static function isSuccessor(RefreshSession $expected, RefreshSession $replacement): bool
    {
        if (
            !$replacement->getId()->equals($expected->getId())
            || $expected->isRevoked()
            || $expected->getRevision() === PHP_INT_MAX
            || $replacement->getRevision() !== $expected->getRevision() + 1
        ) {
            return false;
        }

        if ($replacement->isRevoked()) {
            return self::state($replacement) === self::state($expected->revoke());
        }

        return $replacement->getUserId()->equals($expected->getUserId())
            && $replacement->getAuthenticationVersion() === $expected->getAuthenticationVersion()
            && $replacement->getCreatedAt() == $expected->getCreatedAt()
            && $replacement->getAbsoluteExpiresAt() == $expected->getAbsoluteExpiresAt()
            && $replacement->isRemembered() === $expected->isRemembered()
            && $replacement->getCredentialDigest() !== $expected->getCredentialDigest()
            && $replacement->getLastActivityAt() >= $expected->getLastActivityAt()
            && $expected->isUsableAt($replacement->getLastActivityAt());
    }

    /**
     * Maps the state used for persistence and predecessor comparison
     *
     * @return array<string, string|int>
     */
    private static function state(RefreshSession $session): array
    {
        return [
            'user_id'                => $session->getUserId()->toString(),
            'credential_digest'      => $session->getCredentialDigest(),
            'created_at'             => self::timestamp($session->getCreatedAt()),
            'last_activity_at'       => self::timestamp($session->getLastActivityAt()),
            'idle_expires_at'        => self::timestamp($session->getIdleExpiresAt()),
            'absolute_expires_at'    => self::timestamp($session->getAbsoluteExpiresAt()),
            'authentication_version' => $session->getAuthenticationVersion(),
            'remembered'             => (int) $session->isRemembered(),
            'revision'               => $session->getRevision(),
            'revoked'                => (int) $session->isRevoked()
        ];
    }

    /**
     * Returns lookup parameters with the same instant for both expiry predicates
     *
     * @return list<string>
     */
    private static function activeParameters(UserId $userId, DateTimeImmutable $at): array
    {
        $timestamp = self::timestamp($at);

        return [$userId->toString(), $timestamp, $timestamp];
    }

    /**
     * Stores UTC without losing subsecond rotation and expiry boundaries
     */
    private static function timestamp(DateTimeImmutable $value): string
    {
        return $value->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    /**
     * Appends a globally unique digest, never the transport credential
     */
    private function indexDigest(RefreshSession $session): void
    {
        $this->connection->insert('account_refresh_digest', [
            'digest'     => $session->getCredentialDigest(),
            'session_id' => $session->getId()->toString()
        ]);
    }

    /**
     * Retrieves a digest according to whether it is still current
     *
     * @phpstan-param '='|'<>' $comparison
     */
    private function findByDigest(RefreshCredential $credential, string $comparison): ?RefreshSession
    {
        $sql = <<<SQL
            SELECT s.* FROM account_refresh_digest d JOIN account_refresh_session s ON s.id = d.session_id
            WHERE d.digest = ? AND s.credential_digest $comparison d.digest
            SQL;

        return $this->find($sql, [$credential->digest()]);
    }

    /**
     * Maps an optional authority row
     *
     * @phpstan-param list<string> $parameters
     */
    private function find(string $sql, array $parameters): ?RefreshSession
    {
        /** @var SessionRow|false $row */
        $row = $this->connection->fetchAssociative($sql, $parameters);

        return $row === false ? null : StoredRefreshSession::fromRow($row);
    }

    /**
     * Requires the owning account transaction for locked reads and mutations
     */
    private function requireTransaction(): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('Refresh session writes require the owning account transaction.');
        }
    }
}

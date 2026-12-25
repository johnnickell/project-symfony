<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Repository\Account;

use App\Adapter\Persistence\Account\RefreshDigestRecord;
use App\Adapter\Persistence\Account\RefreshSessionRecord;
use App\Adapter\Persistence\Account\StoredRefreshSession;
use App\Adapter\Persistence\Repository\BaseRepository;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshCredential;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSession;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionRepository;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Domain\Repository\Pagination;
use Fight\Common\Domain\Repository\ResultSet;
use LogicException;

/**
 * Class DoctrineRefreshSessionRepository
 *
 * Stores complete refresh authority and its digest index on the caller's account connection.
 *
 * @phpstan-import-type SessionRow from StoredRefreshSession
 */
final readonly class DoctrineRefreshSessionRepository extends BaseRepository implements RefreshSessionRepository
{
    /**
     * Constructs DoctrineRefreshSessionRepository
     */
    public function __construct(private Connection $connection, EntityManagerInterface $manager)
    {
        parent::__construct($manager, RefreshSessionRecord::class);
    }

    /**
     * Acquires a lock on the refresh-session identity inside the owning transaction
     */
    public function lock(RefreshSessionId $id): bool
    {
        return $this->lockId($id->toString());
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
        $row = $this->fetch('r.id = :value', $id->toString())[0] ?? null;

        return $row === null ? null : self::hydrate($row);
    }

    /**
     * @inheritDoc
     */
    public function getByUserId(UserId $userId, DateTimeImmutable $at, Pagination $pagination): ResultSet
    {
        return $this->page(
            $this->activeSessions($userId, $at),
            $pagination,
            ['createdAt' => 'ASC', 'id' => 'ASC'],
            RefreshSession::class,
            self::hydrate(...)
        );
    }

    /**
     * @inheritDoc
     */
    public function getAllActiveByUserId(UserId $userId, DateTimeImmutable $at): array
    {
        $this->requireTransaction();
        /** @var list<SessionRow> $rows */
        $rows = $this->project(
            $this->activeSessions($userId, $at)->orderBy('r.id'),
            forUpdate: true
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
        /** @var SessionRow|null $row */
        $row = $this->fetch(
            'r.id = :value',
            $expected->getId()->toString(),
            forUpdate: true
        )[0] ?? null;
        if ($row === null || self::state(StoredRefreshSession::fromRow($row)) !== self::state($expected)) {
            return false;
        }

        if (!self::isSuccessor($expected, $replacement)) {
            return false;
        }

        $history = StoredRefreshSession::history($row['used_digests']);
        if (!$replacement->isRevoked()) {
            try {
                $this->connection->transactional(fn () => $this->indexDigest($replacement));
            } catch (UniqueConstraintViolationException) {
                return false;
            }

            $history[] = $expected->getCredentialDigest();
        }

        $record = RefreshSessionRecord::class;
        $this->manager->createQuery(<<<DQL
            UPDATE $record r SET r.userId = :user_id, r.credentialDigest = :credential_digest,
                r.createdAt = :created_at, r.lastActivityAt = :last_activity_at, r.idleExpiresAt = :idle_expires_at,
                r.absoluteExpiresAt = :absolute_expires_at, r.authenticationVersion = :authentication_version,
                r.remembered = :remembered, r.revision = :revision, r.revoked = :revoked,
                r.usedDigests = :used_digests WHERE r.id = :id
            DQL)->setParameters(self::state($replacement) + [
                'used_digests' => json_encode($history, JSON_THROW_ON_ERROR),
                'id'           => $expected->getId()->toString()
            ])->execute();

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
     * Stores UTC without losing subsecond rotation and expiry boundaries
     */
    private static function timestamp(DateTimeImmutable $value): string
    {
        return $value->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    /**
     * Reconstitutes the authority from its mapped scalar projection
     *
     * @param array<string, mixed> $row
     */
    private static function hydrate(array $row): RefreshSession
    {
        /** @var SessionRow $row */
        return StoredRefreshSession::fromRow($row);
    }

    /**
     * Applies the owner and active lifetime filters before counting or paging
     */
    private function activeSessions(UserId $userId, DateTimeImmutable $at): QueryBuilder
    {
        return $this->createQueryBuilder()
            ->where('r.userId = :owner AND r.revoked = 0 AND r.idleExpiresAt > :at AND r.absoluteExpiresAt > :at')
            ->setParameter('owner', $userId->toString())->setParameter('at', self::timestamp($at));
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
        $query = $this->createQueryBuilder()
            ->innerJoin(RefreshDigestRecord::class, 'd', 'ON', 'r.id = d.sessionId')
            ->where('d.digest = :digest AND r.credentialDigest '.$comparison.' d.digest')
            ->setParameter('digest', $credential->digest());
        $row = $this->project($query)[0] ?? null;

        return $row === null ? null : self::hydrate($row);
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

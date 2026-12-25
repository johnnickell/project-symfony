<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Access;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDelivery;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDeliveryId;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrant;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrantId;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrantRepository;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Exception\ActivationDeliveryNotRetryableException;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\DueCredentialDelivery;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\Exception\CredentialDeliveryTransitionException;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\ExpiredCredentialDelivery;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserState;
use Fight\Common\Domain\Exception\DomainException;

/**
 * Class DoctrineActivationGrantRepository
 *
 * Fences every activation and delivery generation write on the account User row through commit.
 *
 * @extends DoctrineGrantRepository<ActivationGrant>
 */
final readonly class DoctrineActivationGrantRepository extends DoctrineGrantRepository implements
    ActivationGrantRepository
{
    /**
     * Constructs DoctrineActivationGrantRepository
     */
    public function __construct(EntityManagerInterface $manager)
    {
        parent::__construct($manager, ActivationGrant::class, ActivationDelivery::class);
    }

    /**
     * @inheritDoc
     */
    public function findDue(DateTimeImmutable $at, int $limit): array
    {
        if ($limit < 1) {
            throw new DomainException('The due work limit must be positive.');
        }

        $rows = $this->due(
            StoredActivationGrant::stamp($at),
            $limit,
            "u.state = 'pending_activation'"
        );

        return array_map(static fn(array $row): DueCredentialDelivery => new DueCredentialDelivery(
            'activation',
            ActivationDeliveryId::fromString($row['delivery_id']),
            UserId::fromString($row['user_id']),
            new DateTimeImmutable($row['work_at'], new DateTimeZone('UTC')),
            (int) $row['revision'],
            CredentialDeliveryStatus::from($row['status'])
        ), $rows);
    }

    /**
     * @inheritDoc
     */
    public function findExpired(DateTimeImmutable $at, int $limit): array
    {
        if ($limit < 1 || $limit > 100) {
            throw new DomainException('The expiry work limit must be between 1 and 100.');
        }

        $rows = $this->expired(StoredActivationGrant::stamp($at), $limit);

        return array_map(static fn(array $row): ExpiredCredentialDelivery => new ExpiredCredentialDelivery(
            'activation',
            ActivationDeliveryId::fromString($row['delivery_id']),
            UserId::fromString($row['user_id']),
            null,
            new DateTimeImmutable($row['work_at'], new DateTimeZone('UTC')),
            (int) $row['revision'],
            CredentialDeliveryStatus::from($row['status'])
        ), $rows);
    }

    /**
     * @inheritDoc
     */
    public function getById(ActivationGrantId $activationGrantId): ?ActivationGrant
    {
        return $this->findGrant('r.id = :value', $activationGrantId->toString());
    }

    /**
     * @inheritDoc
     */
    public function getByDeliveryId(ActivationDeliveryId $activationDeliveryId): ?ActivationGrant
    {
        return $this->findGrant('d.id = :value', $activationDeliveryId->toString());
    }

    /**
     * @inheritDoc
     */
    public function getLatestByUserId(UserId $userId): ?ActivationGrant
    {
        return $this->findLatest($userId);
    }

    /**
     * @inheritDoc
     */
    public function add(ActivationGrant $activationGrant): bool
    {
        $user = $this->lockUser($activationGrant->getUserId());

        return $user !== null && self::isPristineFor($activationGrant, $user)
            && $this->findLatest($user->getId(), forUpdate: true) === null
            && $this->appendGeneration(StoredActivationGrant::state($activationGrant));
    }

    /**
     * @inheritDoc
     */
    public function addSuccessor(ActivationGrant $successor): bool
    {
        $user = $this->lockUser($successor->getUserId());
        if ($user === null || !self::isPristineFor($successor, $user)) {
            return false;
        }

        $current = $this->findLatest($user->getId(), forUpdate: true);

        return $current !== null && self::terminal($current)
            && !$current->isBootstrap() && !$successor->isBootstrap()
            && $this->appendGeneration(StoredActivationGrant::state($successor));
    }

    /**
     * @inheritDoc
     */
    public function replace(ActivationGrant $predecessor, ActivationGrant $replacement): bool
    {
        $user = $this->lockUser($predecessor->getUserId());
        if ($user === null) {
            return false;
        }

        $current = $this->findLatest($user->getId(), forUpdate: true);
        if (
            $current === null || !StoredActivationGrant::matches($current, $predecessor)
            || !self::isSuccessor($user, $current, $replacement)
        ) {
            return false;
        }

        return $this->saveGeneration(StoredActivationGrant::state($replacement));
    }

    /**
     * @inheritDoc
     */
    public function replaceWithSuccessor(
        ActivationGrant $predecessor,
        ActivationGrant $terminalPredecessor,
        ActivationGrant $successor
    ): bool {
        $user = $this->lockUser($predecessor->getUserId());
        if ($user === null || !self::isPristineFor($successor, $user)) {
            return false;
        }

        $current = $this->findLatest($user->getId(), forUpdate: true);
        if (
            $current === null || !StoredActivationGrant::matches($current, $predecessor)
            || !self::terminal($terminalPredecessor) || !self::isSuccessor($user, $current, $terminalPredecessor)
        ) {
            return false;
        }

        if ($current->isBootstrap() !== $successor->isBootstrap()) {
            return false;
        }

        if ($current->isBootstrap()) {
            // Take the write lock mode before checking the clock, in addition to the existing row locks.
            $connection = $this->manager->getConnection();
            $connection->executeStatement('LOCK TABLE activation_grants IN ROW EXCLUSIVE MODE');
            $unexpired = $connection->fetchOne(
                <<<'SQL'
                SELECT 1 FROM activation_grants
                WHERE id = ? AND bootstrap AND expires_at > (clock_timestamp() AT TIME ZONE 'UTC')
                SQL,
                [$current->getId()->toString()]
            ) !== false;
            if (!$unexpired) {
                return false;
            }
        }

        return $this->replaceAndAppend(
            StoredActivationGrant::state($terminalPredecessor),
            StoredActivationGrant::state($successor)
        );
    }

    /**
     * Validates a proposed next revision by replaying a public aggregate transition
     */
    private static function isSuccessor(User $user, ActivationGrant $current, ActivationGrant $next): bool
    {
        if (
            !$current->isIssued() || $current->getRevision() === PHP_INT_MAX
            || $next->getRevision() !== $current->getRevision() + 1
        ) {
            return false;
        }

        $revokedAt = $next->getRevokedAt();
        if ($revokedAt !== null) {
            return StoredActivationGrant::matches($current->revoke($revokedAt), $next);
        }

        $consumedAt = $next->getConsumedAt();
        if ($consumedAt !== null) {
            // AccessControl persists the activating User and session before consuming the grant.
            return $user->getState() === UserState::ACTIVE
                && $user->getUpdatedAt() == $consumedAt
                && self::hasDeliveryOwner($current, $user)
                && $current->isUsableAt($consumedAt)
                && StoredActivationGrant::matches($current->consume($consumedAt), $next);
        }

        $delivery = $next->getDelivery();
        $status = $delivery->getStatus();
        if (
            $status === CredentialDeliveryStatus::EXPIRED
            && StoredActivationGrant::matches($current->expireDeliveryAt($current->getExpiresAt()), $next)
        ) {
            return true;
        }

        if (!self::isAuthorized($current, $user)) {
            return false;
        }

        try {
            if ($status === CredentialDeliveryStatus::CLAIMED) {
                $token = $delivery->getClaimToken();
                $at = $delivery->getClaimedAt();
                $lease = $delivery->getLeaseUntil();

                return $token !== null && $at !== null && $lease !== null
                    && StoredActivationGrant::matches($current->claimDelivery($token, $at, $lease), $next);
            }

            if ($status === CredentialDeliveryStatus::PENDING) {
                return StoredActivationGrant::matches($current->requestDeliveryRetry(), $next);
            }

            $token = $current->getDelivery()->getClaimToken();
            $at = $delivery->getLastOutcomeAt();
            if ($token === null || $at === null) {
                return false;
            }

            $failure = $delivery->getLastFailure();
            $replayed = match ($status) {
                CredentialDeliveryStatus::DELIVERED         => $current->confirmDelivery($token, $at),
                CredentialDeliveryStatus::PERMANENT_FAILURE => $current->failDeliveryPermanently($token, $at),
                CredentialDeliveryStatus::EXPIRED, CredentialDeliveryStatus::RETRY_PENDING =>
                    $failure === null ? null : $current->failDelivery($token, $at, $failure),
                CredentialDeliveryStatus::INVALIDATED => null
            };

            return $replayed !== null && StoredActivationGrant::matches($replayed, $next);
        } catch (CredentialDeliveryTransitionException | ActivationDeliveryNotRetryableException) {
            return false;
        }
    }

    /**
     * Requires current pending authority for the canonical delivery address
     */
    private static function isAuthorized(ActivationGrant $grant, User $user): bool
    {
        return $user->getState() === UserState::PENDING_ACTIVATION && self::hasDeliveryOwner($grant, $user);
    }

    /**
     * Checks the current owner and canonical delivery address
     */
    private static function hasDeliveryOwner(ActivationGrant $grant, User $user): bool
    {
        return $grant->ownsDelivery($grant->getDelivery()->getId(), $user->getId())
            && $grant->getDelivery()->getEmail()->canonical() === $user->getEmail()->canonical();
    }

    /**
     * Validates initial state before inserting any generation
     */
    private static function isPristineFor(ActivationGrant $grant, User $user): bool
    {
        return $grant->isIssued() && $grant->getRevision() === 0 && self::isAuthorized($grant, $user)
            && $grant->getDelivery()->isPristine()
            && preg_match('/\A[0-9a-f]{64}\z/', $grant->getCredentialHash()) === 1;
    }

    /**
     * Requires terminal authority without recoverable material
     */
    private static function terminal(ActivationGrant $grant): bool
    {
        return !$grant->isIssued() && !$grant->getDelivery()->hasRecoverableMaterial();
    }

    /**
     * Reads the latest generation; writers must already hold the User lock
     */
    private function findLatest(UserId $id, bool $forUpdate = false): ?ActivationGrant
    {
        return $this->findGrant('r.userId = :value', $id->toString(), latest: true, forUpdate: $forUpdate);
    }
}

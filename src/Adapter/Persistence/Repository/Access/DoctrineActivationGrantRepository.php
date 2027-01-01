<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Repository\Access;

use App\Adapter\Persistence\Access\ActivationGrantRow;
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
    public function __construct(EntityManagerInterface $entityManager)
    {
        parent::__construct($entityManager, ActivationGrant::class, ActivationDelivery::class);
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
            ActivationGrantRow::formatTimestamp($at),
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

        $rows = $this->expired(ActivationGrantRow::formatTimestamp($at), $limit);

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
            && $this->appendGeneration(ActivationGrantRow::toDatabaseRow($activationGrant));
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
            && $this->appendGeneration(ActivationGrantRow::toDatabaseRow($successor));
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
            $current === null || !ActivationGrantRow::matches($current, $predecessor)
            || !self::isSuccessor($user, $current, $replacement)
        ) {
            return false;
        }

        $requireUnexpired = $current->isBootstrap()
            && $replacement->getDelivery()->getStatus() === CredentialDeliveryStatus::PENDING;
        if ($requireUnexpired) {
            $this->lockGrantTableForWrite();
        }

        return $this->saveGeneration(ActivationGrantRow::toDatabaseRow($replacement), $requireUnexpired);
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
            $current === null || !ActivationGrantRow::matches($current, $predecessor)
            || !self::terminal($terminalPredecessor) || !self::isSuccessor($user, $current, $terminalPredecessor)
        ) {
            return false;
        }

        if ($current->isBootstrap() !== $successor->isBootstrap()) {
            return false;
        }

        if ($current->isBootstrap()) {
            $this->lockGrantTableForWrite();
        }

        return $this->replaceAndAppend(
            ActivationGrantRow::toDatabaseRow($terminalPredecessor),
            ActivationGrantRow::toDatabaseRow($successor),
            requireUnexpired: $current->isBootstrap()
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
            return ActivationGrantRow::matches($current->revoke($revokedAt), $next);
        }

        $consumedAt = $next->getConsumedAt();
        if ($consumedAt !== null) {
            // AccessControl persists the activating User and session before consuming the grant.
            return $user->getState() === UserState::ACTIVE
                && $user->getUpdatedAt() == $consumedAt
                && self::hasDeliveryOwner($current, $user)
                && $current->isUsableAt($consumedAt)
                && ActivationGrantRow::matches($current->consume($consumedAt), $next);
        }

        $delivery = $next->getDelivery();
        $status = $delivery->getStatus();
        if (
            $status === CredentialDeliveryStatus::EXPIRED
            && ActivationGrantRow::matches($current->expireDeliveryAt($current->getExpiresAt()), $next)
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
                    && ActivationGrantRow::matches($current->claimDelivery($token, $at, $lease), $next);
            }

            if ($status === CredentialDeliveryStatus::PENDING) {
                return ActivationGrantRow::matches($current->requestDeliveryRetry(), $next);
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

            return $replayed !== null && ActivationGrantRow::matches($replayed, $next);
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
     * Acquires the table write lock after the User and generation locks, before evaluating live expiry
     */
    private function lockGrantTableForWrite(): void
    {
        $this->manager->getConnection()->executeStatement('LOCK TABLE activation_grants IN ROW EXCLUSIVE MODE');
    }

    /**
     * Reads the latest generation; writers must already hold the User lock
     */
    private function findLatest(UserId $id, bool $forUpdate = false): ?ActivationGrant
    {
        return $this->findGrant('r.userId = :value', $id->toString(), latest: true, forUpdate: $forUpdate);
    }
}

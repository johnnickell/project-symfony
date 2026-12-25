<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Repository\Access;

use App\Adapter\Persistence\Access\StoredPasswordResetGrant;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\DueCredentialDelivery;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\Exception\CredentialDeliveryTransitionException;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\ExpiredCredentialDelivery;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetDelivery;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetDeliveryId;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrant;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrantId;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrantRepository;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Domain\Exception\DomainException;

/**
 * Class DoctrinePasswordResetGrantRepository
 *
 * Fences each reset generation and its delivery on the account User row through commit.
 *
 * @extends DoctrineGrantRepository<PasswordResetGrant>
 */
final readonly class DoctrinePasswordResetGrantRepository extends DoctrineGrantRepository implements
    PasswordResetGrantRepository
{
    /**
     * Constructs DoctrinePasswordResetGrantRepository
     */
    public function __construct(EntityManagerInterface $entityManager)
    {
        parent::__construct($entityManager, PasswordResetGrant::class, PasswordResetDelivery::class);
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
            StoredPasswordResetGrant::stamp($at),
            $limit,
            "u.state = 'active' AND u.passwordHash IS NOT NULL
                AND u.authenticationVersion = r.authority.authenticationVersion
                AND u.canonicalRevision = r.authority.canonicalEmailRevision"
        );

        return array_map(static fn(array $row): DueCredentialDelivery => new DueCredentialDelivery(
            'password_reset',
            PasswordResetDeliveryId::fromString($row['delivery_id']),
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

        $rows = $this->expired(StoredPasswordResetGrant::stamp($at), $limit);

        return array_map(static fn(array $row): ExpiredCredentialDelivery => new ExpiredCredentialDelivery(
            'password_reset',
            PasswordResetDeliveryId::fromString($row['delivery_id']),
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
    public function getById(PasswordResetGrantId $passwordResetGrantId): ?PasswordResetGrant
    {
        return $this->find('r.id = :value', $passwordResetGrantId->toString());
    }

    /**
     * @inheritDoc
     */
    public function getByDeliveryId(PasswordResetDeliveryId $passwordResetDeliveryId): ?PasswordResetGrant
    {
        return $this->find('d.id = :value', $passwordResetDeliveryId->toString());
    }

    /**
     * @inheritDoc
     */
    public function getLatestByUserId(UserId $userId): ?PasswordResetGrant
    {
        return $this->findLatest($userId);
    }

    /**
     * @inheritDoc
     */
    public function add(PasswordResetGrant $passwordResetGrant): bool
    {
        $user = $this->lockUser($passwordResetGrant->getUserId());

        return $user !== null && self::isPristineFor($passwordResetGrant, $user)
            && $this->findLatest($user->getId(), forUpdate: true) === null
            && $this->appendGeneration(StoredPasswordResetGrant::state($passwordResetGrant));
    }

    /**
     * @inheritDoc
     */
    public function appendAfterTerminal(PasswordResetGrant $terminalPredecessor, PasswordResetGrant $successor): bool
    {
        $user = $this->lockUser($terminalPredecessor->getUserId());
        if ($user === null || !self::isPristineFor($successor, $user)) {
            return false;
        }

        $current = $this->findLatest($user->getId(), forUpdate: true);

        return $current !== null && self::terminal($current) && StoredPasswordResetGrant::matches(
            $current,
            $terminalPredecessor
        ) && $this->appendGeneration(StoredPasswordResetGrant::state($successor));
    }

    /**
     * @inheritDoc
     */
    public function replace(PasswordResetGrant $predecessor, PasswordResetGrant $replacement): bool
    {
        $user = $this->lockUser($predecessor->getUserId());
        if ($user === null) {
            return false;
        }

        $current = $this->findLatest($user->getId(), forUpdate: true);
        if (
            $current === null || !StoredPasswordResetGrant::matches($current, $predecessor)
            || !self::isSuccessor($user, $current, $replacement)
        ) {
            return false;
        }

        return $this->saveGeneration(StoredPasswordResetGrant::state($replacement));
    }

    /**
     * @inheritDoc
     */
    public function replaceWithSuccessor(
        PasswordResetGrant $predecessor,
        PasswordResetGrant $terminalPredecessor,
        PasswordResetGrant $successor
    ): bool {
        $user = $this->lockUser($predecessor->getUserId());
        if ($user === null || !self::isPristineFor($successor, $user)) {
            return false;
        }

        $current = $this->findLatest($user->getId(), forUpdate: true);
        if (
            $current === null || !StoredPasswordResetGrant::matches($current, $predecessor)
            || !self::terminal($terminalPredecessor) || !self::isSuccessor($user, $current, $terminalPredecessor)
        ) {
            return false;
        }

        return $this->replaceAndAppend(
            StoredPasswordResetGrant::state($terminalPredecessor),
            StoredPasswordResetGrant::state($successor)
        );
    }

    /**
     * Validates the proposed public transition by applying it to the persisted predecessor
     */
    private static function isSuccessor(User $user, PasswordResetGrant $current, PasswordResetGrant $next): bool
    {
        if (
            !$current->isIssued() || $current->getRevision() === PHP_INT_MAX
            || $next->getRevision() !== $current->getRevision() + 1
        ) {
            return false;
        }

        if ($next->getRevokedAt() instanceof DateTimeImmutable) {
            return StoredPasswordResetGrant::matches($current->revoke($next->getRevokedAt()), $next);
        }

        $consumedAt = $next->getConsumedAt();
        if ($consumedAt !== null) {
            return self::isAuthorized($current, $user) && $current->isUsableAt($consumedAt)
                && StoredPasswordResetGrant::matches($current->consume($consumedAt), $next);
        }

        $delivery = $next->getDelivery();
        $status = $delivery->getStatus();
        if ($status === CredentialDeliveryStatus::INVALIDATED) {
            return StoredPasswordResetGrant::matches($current->invalidateDelivery(), $next);
        }

        if (
            $status === CredentialDeliveryStatus::EXPIRED
            && StoredPasswordResetGrant::matches($current->expireDeliveryAt($current->getExpiresAt()), $next)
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
                    && StoredPasswordResetGrant::matches($current->claimDelivery($token, $at, $lease), $next);
            }

            if ($status === CredentialDeliveryStatus::PENDING) {
                return StoredPasswordResetGrant::matches($current->requestDeliveryRetry(), $next);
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
                    $failure === null ? null : $current->failDelivery($token, $at, $failure)
            };

            return $replayed !== null && StoredPasswordResetGrant::matches($replayed, $next);
        } catch (CredentialDeliveryTransitionException) {
            return false;
        }
    }

    /**
     * Requires the current eligible identity and both issuing authority counters
     */
    private static function isAuthorized(PasswordResetGrant $grant, User $user): bool
    {
        return $user->getPasswordHash() !== null && $grant->isAuthorizedBy($user);
    }

    /**
     * Validates first-revision state before inserting any new generation
     */
    private static function isPristineFor(PasswordResetGrant $grant, User $user): bool
    {
        return $grant->isIssued() && $grant->getRevision() === 0 && self::isAuthorized($grant, $user)
            && $grant->ownsDelivery($grant->getDelivery()->getId(), $user->getId())
            && $grant->getDelivery()->isPristine();
    }

    /**
     * Requires terminal authority without recoverable material
     */
    private static function terminal(PasswordResetGrant $grant): bool
    {
        return !$grant->isIssued() && !$grant->getDelivery()->hasRecoverableMaterial();
    }

    /**
     * Reads the latest generation; writers must already hold the User lock
     */
    private function findLatest(UserId $id, bool $forUpdate = false): ?PasswordResetGrant
    {
        return $this->find('r.userId = :value', $id->toString(), latest: true, forUpdate: $forUpdate);
    }

    /**
     * Validates the complete domain state skipped by constructorless ORM hydration
     */
    private function find(
        string $condition,
        string $key,
        bool $latest = false,
        bool $forUpdate = false
    ): ?PasswordResetGrant {
        $grant = $this->findGrant($condition, $key, $latest, $forUpdate);
        if ($grant !== null) {
            StoredPasswordResetGrant::assertValid($grant);
        }

        return $grant;
    }
}

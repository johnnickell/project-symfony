<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Repository\Access;

use App\Adapter\Persistence\Access\AccountCatalogWriteLock;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDeliveryId;
use Fight\AccessControl\Domain\AccessControl\Bootstrap\BootstrapEligibility;
use Fight\AccessControl\Domain\AccessControl\Bootstrap\BootstrapEvidence;
use Fight\AccessControl\Domain\AccessControl\Bootstrap\BootstrapEvidenceRepository;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use LogicException;

/**
 * Class DbalBootstrapEvidenceRepository
 *
 * Keeps one permanent installation record on the account transaction.
 */
final readonly class DbalBootstrapEvidenceRepository implements BootstrapEvidenceRepository
{
    /**
     * Constructs DbalBootstrapEvidenceRepository
     */
    public function __construct(
        private Connection $accountConnection,
        private RoleId $managedSuperAdminRoleId,
        private string $freshInstallationMarker
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getEligibilityUnderGuard(): BootstrapEligibility
    {
        if (!AccountCatalogWriteLock::tryLock($this->accountConnection)) {
            return BootstrapEligibility::UNKNOWN;
        }

        if ($this->accountConnection->fetchOne('SELECT id FROM bootstrap_evidence WHERE id = 1') !== false) {
            return BootstrapEligibility::COMMITTED;
        }

        if ($this->accountConnection->fetchOne('SELECT 1 FROM activation_grants WHERE bootstrap LIMIT 1') !== false) {
            return BootstrapEligibility::PENDING;
        }

        $existingSuperAdmin = $this->accountConnection->fetchOne(
            <<<'SQL'
            SELECT 1 FROM users u
            WHERE jsonb_exists(u.role_ids, ?)
                OR EXISTS (SELECT 1 FROM roles r WHERE r.name = ? AND jsonb_exists(u.role_ids, r.id))
            LIMIT 1
            SQL,
            [$this->managedSuperAdminRoleId->toString(), Role::SUPER_ADMIN_NAME]
        );

        if ($existingSuperAdmin !== false) {
            return BootstrapEligibility::OCCUPIED;
        }

        $freshInstallation = is_file($this->freshInstallationMarker) && !is_link($this->freshInstallationMarker);

        return $freshInstallation ? BootstrapEligibility::ELIGIBLE : BootstrapEligibility::UNKNOWN;
    }

    /**
     * @inheritDoc
     */
    public function add(BootstrapEvidence $evidence): void
    {
        AccountCatalogWriteLock::lock($this->accountConnection);
        $insertedRowCount = $this->accountConnection->insert('bootstrap_evidence', [
            'id'                     => 1,
            'system_id'              => $evidence->systemId->toString(),
            'user_id'                => $evidence->userId->toString(),
            'activation_delivery_id' => $evidence->activationDeliveryId->toString(),
            'occurred_at'            => $evidence->occurredAt
                ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u')
        ]);
        if ((int) $insertedRowCount !== 1) {
            throw new LogicException('The mandatory bootstrap evidence was not stored.');
        }
    }

    /**
     * Finds the original committed delivery by the operator's retained identity
     */
    public function findOriginalActivationDeliveryId(UserId $userId): ?ActivationDeliveryId
    {
        return $this->accountConnection->transactional(function () use ($userId): ?ActivationDeliveryId {
            AccountCatalogWriteLock::lock($this->accountConnection);
            $storedActivationDeliveryId = $this->accountConnection->fetchOne(
                'SELECT activation_delivery_id FROM bootstrap_evidence WHERE id = 1 AND user_id = ?',
                [$userId->toString()]
            );
            if ($storedActivationDeliveryId === false) {
                return null;
            }

            if (!is_string($storedActivationDeliveryId)) {
                throw new LogicException('Invalid bootstrap evidence.');
            }

            return ActivationDeliveryId::fromString($storedActivationDeliveryId);
        });
    }
}

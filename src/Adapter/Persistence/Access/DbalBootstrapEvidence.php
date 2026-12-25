<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Access;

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
 * Class DbalBootstrapEvidence
 *
 * Keeps one permanent installation record on the account transaction.
 */
final readonly class DbalBootstrapEvidence implements BootstrapEvidenceRepository
{
    /**
     * Constructs DbalBootstrapEvidence
     */
    public function __construct(private Connection $connection, private RoleId $superAdmin)
    {
    }

    /**
     * @inheritDoc
     */
    public function getEligibilityUnderGuard(): BootstrapEligibility
    {
        if (!DbalCatalog::tryLock($this->connection)) {
            return BootstrapEligibility::UNKNOWN;
        }

        if ($this->connection->fetchOne('SELECT id FROM bootstrap_evidence WHERE id = 1') !== false) {
            return BootstrapEligibility::COMMITTED;
        }

        if ($this->connection->fetchOne('SELECT 1 FROM activation_grants WHERE bootstrap LIMIT 1') !== false) {
            return BootstrapEligibility::PENDING;
        }

        $occupied = $this->connection->fetchOne(
            <<<'SQL'
            SELECT 1 FROM users u
            WHERE jsonb_exists(u.role_ids, ?)
                OR EXISTS (SELECT 1 FROM roles r WHERE r.name = ? AND jsonb_exists(u.role_ids, r.id))
            LIMIT 1
            SQL,
            [$this->superAdmin->toString(), Role::SUPER_ADMIN_NAME]
        );

        return $occupied === false ? BootstrapEligibility::ELIGIBLE : BootstrapEligibility::OCCUPIED;
    }

    /**
     * @inheritDoc
     */
    public function add(BootstrapEvidence $evidence): void
    {
        DbalCatalog::lock($this->connection);
        $inserted = $this->connection->insert('bootstrap_evidence', [
            'id'                     => 1,
            'system_id'              => $evidence->systemId->toString(),
            'user_id'                => $evidence->userId->toString(),
            'activation_delivery_id' => $evidence->activationDeliveryId->toString(),
            'occurred_at'            => DbalCatalog::timestamp($evidence->occurredAt)
        ]);
        if ((int) $inserted !== 1) {
            throw new LogicException('The mandatory bootstrap evidence was not stored.');
        }
    }

    /**
     * Finds the original committed delivery by the operator's retained identity
     */
    public function originalDelivery(UserId $user): ?ActivationDeliveryId
    {
        return $this->connection->transactional(function () use ($user): ?ActivationDeliveryId {
            DbalCatalog::lock($this->connection);
            $id = $this->connection->fetchOne(
                'SELECT activation_delivery_id FROM bootstrap_evidence WHERE id = 1 AND user_id = ?',
                [$user->toString()]
            );
            if ($id === false) {
                return null;
            }

            if (!is_string($id)) {
                throw new LogicException('Invalid bootstrap evidence.');
            }

            return ActivationDeliveryId::fromString($id);
        });
    }
}

<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Repository\Account;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditEvidence;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditEvidenceRepository;
use LogicException;

/**
 * Class DbalAuditEvidenceRepository
 *
 * Appends restricted, complete package evidence inside the account mutation transaction.
 */
final readonly class DbalAuditEvidenceRepository implements AuditEvidenceRepository
{
    /**
     * Constructs DbalAuditEvidenceRepository
     */
    public function __construct(private Connection $connection)
    {
    }

    /**
     * @inheritDoc
     */
    public function add(AuditEvidence $evidence): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('Account audit requires the owning account transaction.');
        }

        $this->connection->insert('account_audit', [
            'id'       => $evidence->getId()->toString(),
            'evidence' => $evidence->toArray()
        ], ['evidence' => Types::JSON]);
    }
}

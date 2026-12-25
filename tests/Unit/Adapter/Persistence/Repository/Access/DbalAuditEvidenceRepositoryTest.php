<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Persistence\Repository\Access;

use App\Adapter\Persistence\Repository\Access\DbalAuditEvidenceRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditAction;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditEvidence;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditSessionRevocation;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditSubject;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\SessionRevocationReason;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Tests persistence of restricted session revocation facts
 */
#[CoversClass(DbalAuditEvidenceRepository::class)]
final class DbalAuditEvidenceRepositoryTest extends TestCase
{
    /**
     * Keeps complete admitted facts, including reason and exact time, in the same database operation
     */
    public function testPersistsTheCompleteRevocation(): void
    {
        $evidence = self::revocation();
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->expects($this->once())->method('insert')->with('audit_records', [
            'id'       => $evidence->getId()->toString(),
            'evidence' => [
                'id'          => $evidence->getId()->toString(),
                'actor'       => ['kind' => 'user', 'id' => 'c7afc41c-4acd-472b-8aac-3bf7d8740424'],
                'subject'     => ['kind' => 'user', 'id' => 'd17e0244-c504-4954-9d56-b1a9d11da4a7'],
                'action'      => AuditAction::SESSION_ADMINISTRATIVELY_REVOKED->value,
                'occurred_at' => '2026-12-02T10:15:32.120300+01:00',
                'correlation' => null,
                'facts'       => [
                    'session_id' => '17f5bd19-682e-493d-8c1d-669354234831',
                    'before'     => 3,
                    'after'      => 4,
                    'reason'     => 'Device decommissioned'
                ]
            ]
        ], ['evidence' => Types::JSON]);

        new DbalAuditEvidenceRepository($connection)->add($evidence);
    }

    /**
     * Rejects independent writes with no owning transaction
     */
    public function testRejectsAutocommit(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(false);
        $connection->expects($this->never())->method('insert');

        $this->expectException(LogicException::class);

        new DbalAuditEvidenceRepository($connection)->add(self::revocation());
    }

    /**
     * Propagates a storage failure so the owning unit of work can roll back
     */
    public function testKeepsStorageFailureFatal(): void
    {
        $failure = new RuntimeException('Storage unavailable');
        $connection = $this->createStub(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('insert')->willThrowException($failure);

        $this->expectExceptionObject($failure);

        new DbalAuditEvidenceRepository($connection)->add(self::revocation());
    }

    /**
     * Creates admitted evidence with a trimmed administrative reason
     */
    private static function revocation(): AuditEvidence
    {
        return AuditEvidence::record(
            UserId::fromString('c7afc41c-4acd-472b-8aac-3bf7d8740424'),
            new AuditSubject(UserId::fromString('d17e0244-c504-4954-9d56-b1a9d11da4a7')),
            AuditAction::SESSION_ADMINISTRATIVELY_REVOKED,
            new DateTimeImmutable('2026-12-02T10:15:32.120300+01:00'),
            new AuditSessionRevocation(
                RefreshSessionId::fromString('17f5bd19-682e-493d-8c1d-669354234831'),
                3,
                4,
                SessionRevocationReason::fromString('  Device decommissioned  ')
            ),
            null
        );
    }
}

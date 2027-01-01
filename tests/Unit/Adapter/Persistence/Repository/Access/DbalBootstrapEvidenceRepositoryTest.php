<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Persistence\Repository\Access;

use App\Adapter\Persistence\Access\AccountCatalogWriteLock;
use App\Adapter\Persistence\Repository\Access\DbalBootstrapEvidenceRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDeliveryId;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\Bootstrap\BootstrapEligibility;
use Fight\AccessControl\Domain\AccessControl\Bootstrap\BootstrapEvidence;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Class DbalBootstrapEvidenceRepositoryTest
 */
#[CoversClass(DbalBootstrapEvidenceRepository::class)]
#[CoversClass(AccountCatalogWriteLock::class)]
final class DbalBootstrapEvidenceRepositoryTest extends TestCase
{
    /**
     * Only a verified, empty installation can stage account writes
     *
     * @param list<int|false> $reads
     */
    #[DataProvider('eligibility')]
    public function testEligibilityUsesTheSharedFence(
        array $reads,
        BootstrapEligibility $expected,
        string $marker = ''
    ): void {
        $database = $this->createMock(Connection::class);
        $database->method('isTransactionActive')->willReturn(true);
        $read = 0;
        $database->expects($this->exactly(count($reads)))->method('fetchOne')->willReturnCallback(
            static function (string $sql) use ($reads, &$read): int|false {
                if ($read === 3) {
                    self::assertSame('SELECT 1 FROM users LIMIT 1', $sql);
                }

                return $reads[$read++];
            }
        );
        $database->expects($this->never())->method('insert');

        $evidence = new DbalBootstrapEvidenceRepository($database, $marker);
        self::assertSame($expected, $evidence->getEligibilityUnderGuard());
    }

    /**
     * Supplies observations in fence, receipt, bootstrap grant and User order
     *
     * @return iterable<array{list<int|false>, BootstrapEligibility, 2?: string}>
     */
    public static function eligibility(): iterable
    {
        yield 'missing fence' => [[false], BootstrapEligibility::UNKNOWN];
        yield 'committed record' => [[1, 1], BootstrapEligibility::COMMITTED, __FILE__];
        yield 'unreconciled grant marker' => [[1, false, 1], BootstrapEligibility::PENDING];
        yield 'ordinary User' => [[1, false, false, 1], BootstrapEligibility::OCCUPIED, __FILE__];
        yield 'fresh installation' => [[1, false, false, false], BootstrapEligibility::ELIGIBLE, __FILE__];
        yield 'unverified installation' => [[1, false, false, false], BootstrapEligibility::UNKNOWN];
    }

    /**
     * Records one attempt under the existing transaction and rejects a skipped permanent write
     */
    public function testPermanentEvidenceMustActuallyBeInserted(): void
    {
        $actor = SystemId::generate();
        $user = UserId::generate();
        $delivery = ActivationDeliveryId::generate();
        $time = new DateTimeImmutable('2026-12-25 12:34:56.123456-06:00');
        $database = $this->createMock(Connection::class);
        $database->method('isTransactionActive')->willReturn(true);
        $database->method('fetchOne')->willReturn(1);
        $database->expects($this->exactly(2))->method('insert')->with('bootstrap_evidence', [
            'id'                     => 1,
            'system_id'              => $actor->toString(),
            'user_id'                => $user->toString(),
            'activation_delivery_id' => $delivery->toString(),
            'occurred_at'            => '2026-12-25 18:34:56.123456'
        ])->willReturn(1, 0);
        $repository = new DbalBootstrapEvidenceRepository($database, '');
        $evidence = new BootstrapEvidence($actor, $user, $delivery, $time);

        $repository->add($evidence);
        $this->expectException(LogicException::class);
        $repository->add($evidence);
    }

    /**
     * Reads only the matching permanent identity and refuses malformed evidence
     */
    public function testGuardedInspectionUsesTheExactAttempt(): void
    {
        $delivery = ActivationDeliveryId::generate();
        $database = $this->createStub(Connection::class);
        $database->method('isTransactionActive')->willReturn(true);
        $database->method('transactional')->willReturnCallback(static fn(callable $read): mixed => $read());
        $database->method('fetchOne')->willReturn(1, $delivery->toString(), 1, false, 1, 42);
        $repository = new DbalBootstrapEvidenceRepository($database, '');

        self::assertTrue($repository->findOriginalActivationDeliveryId(UserId::generate())?->equals($delivery));
        self::assertNull($repository->findOriginalActivationDeliveryId(UserId::generate()));
        $this->expectException(LogicException::class);
        $repository->findOriginalActivationDeliveryId(UserId::generate());
    }
}

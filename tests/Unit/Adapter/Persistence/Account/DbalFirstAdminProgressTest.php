<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Persistence\Account;

use App\Adapter\Persistence\Account\DbalCatalog;
use App\Adapter\Persistence\Account\DbalFirstAdminProgress;
use App\Application\Account\FirstAdminReservation;
use ArrayObject;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationCredential;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrant;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationOrigin;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleName;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\Common\Domain\Messaging\MessageId;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests the exclusive reservation and audited completion boundary
 */
#[CoversClass(DbalFirstAdminProgress::class)]
#[CoversClass(DbalCatalog::class)]
#[CoversClass(FirstAdminReservation::class)]
final class DbalFirstAdminProgressTest extends TestCase
{
    private const string EMAIL = 'owner@example.test';

    /**
     * Persists a fresh identity after installation only, then recovers it without rewriting the catalog
     */
    public function testReservesOnce(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(false, true, false, true, false, true);
        $connection->method('transactional')->willReturnCallback(static fn(callable $work): mixed => $work());
        $connection->method('fetchOne')->willReturn(1);
        $progress = (object) ['persisted' => false];
        $order = new ArrayObject();
        $connection->method('fetchAssociative')->willReturnCallback(static fn() => $progress->persisted);
        $connection->expects($this->once())->method('insert')->with('account_first_admin', self::anything())
            ->willReturnCallback(static function (string $table, array $row) use ($progress, $order): int {
                $order->append('persist');
                $progress->persisted = $row + ['completed' => false];

                return 1;
            });
        $subject = new DbalFirstAdminProgress($connection, $this->createStub(UserRepository::class));
        $email = EmailAddress::fromString(self::EMAIL);
        $owner = $subject->reserve($email, static function () use ($order): void {
            $order->append('initialize');
        });
        $resumed = $subject->reserve($email, static fn() => self::fail('Catalog was initialized again.'));
        self::assertTrue($owner->userId->equals($resumed->userId));
        self::assertTrue($owner->invite->equals($resumed->invite));
        self::assertTrue($owner->assign->equals($resumed->assign));
        self::assertFalse($resumed->complete);
        self::assertSame(['initialize', 'persist'], $order->getArrayCopy());
        $this->expectExceptionMessage('First administrator is reserved for another identity.');
        $subject->reserve(
            EmailAddress::fromString('other@example.test'),
            static fn() => self::fail('Unexpected write.')
        );
    }

    /**
     * Refuses to claim durability while an outer transaction can still undo the reservation
     */
    public function testRefusesNestedReservation(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $subject = new DbalFirstAdminProgress($connection, $this->createStub(UserRepository::class));
        $this->expectException(LogicException::class);
        $subject->reserve(EmailAddress::fromString(self::EMAIL), static fn() => self::fail('Unexpected write.'));
    }

    /**
     * Verifies exact invitation generation and role assignment before recording completion
     */
    #[DataProvider('completionOutcomes')]
    public function testCompletesOnlyAuditedAssignment(bool $completed, bool $audited): void
    {
        $at = new DateTimeImmutable();
        $reservation = new FirstAdminReservation(
            UserId::generate(),
            MessageId::generate(),
            MessageId::generate(),
            false
        );
        $user = User::invite($reservation->userId, EmailAddress::fromString(self::EMAIL), $at);
        $grant = ActivationGrant::issue(
            ActivationOrigin::PRIVATE_INVITATION,
            $reservation->userId,
            ActivationCredential::fromString(str_repeat('c', 64)),
            $at,
            $at->modify('+1 day'),
            $user->getEmail(),
            'synthetic'
        );
        $role = Role::defineManaged(RoleId::generate(), RoleName::fromString('ROLE_OWNER'), [], $at);
        $user->assignRole($role->getId(), $at);
        $users = $this->createStub(UserRepository::class);
        $users->method('getById')->willReturn($user);
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('transactional')->willReturnCallback(static fn(callable $work): mixed => $work());
        $connection->method('fetchAssociative')->willReturn(['email' => self::EMAIL, 'completed' => $completed]);
        $connection->method('fetchOne')->willReturnCallback(static function (
            string $sql,
            array $params
        ) use (
            $grant,
            $reservation,
            $role,
            $audited
        ): int|false {
            if ($params === []) {
                return 1;
            }

            $query = json_decode($params[0], true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($reservation->userId->toString(), $query['subject']['id']);
            if ($query['action'] === 'user.invited') {
                self::assertSame($reservation->invite->toString(), $query['correlation']['message_id']);
                self::assertSame($grant->getId()->toString(), $query['facts']['grant_after']['id']);

                return 1;
            }

            self::assertSame($reservation->assign->toString(), $query['correlation']['message_id']);
            self::assertSame($role->getRevision()->toString(), $query['facts']['role_reference_revision']);

            return $audited ? 1 : false;
        });
        $connection->expects($this->exactly((int) (!$completed && $audited)))->method('update');
        $subject = new DbalFirstAdminProgress($connection, $users);
        self::assertTrue($subject->invited($reservation, $grant));
        if (!$completed && !$audited) {
            $this->expectExceptionMessage('First administrator assignment is not confirmed.');
        }

        $subject->complete($reservation, $role);
    }

    /**
     * Supplies completed, audited and unproven assignment cases
     *
     * @return iterable<string, array{bool, bool}>
     */
    public static function completionOutcomes(): iterable
    {
        yield 'already complete' => [true, false];
        yield 'confirmed' => [false, true];
        yield 'missing audit' => [false, false];
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Account;

use App\Adapter\Console\Account\BootstrapFirstAdminCommand;
use App\Application\Account\FirstAdmin;
use App\Application\Account\FirstAdminProgress;
use App\Application\Account\FirstAdminReservation;
use App\Application\Account\HumanAccountPolicy;
use Closure;
use DateTimeImmutable;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationCredential;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrant;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrantRepository;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationOrigin;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditEvidence;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditEvidenceRepository;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\Permission\Permission;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionRepository;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionTier;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRepository;
use Fight\AccessControl\Domain\AccessControl\User\Command\AssignRoleToUser;
use Fight\AccessControl\Domain\AccessControl\User\Command\InvitePendingUser;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Domain\Messaging\Command\CommandMessage;
use Fight\Common\Domain\Messaging\MessageId;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Tests admission and recovery of the reserved human identity
 */
#[CoversClass(BootstrapFirstAdminCommand::class)]
#[CoversClass(FirstAdmin::class)]
#[CoversClass(FirstAdminReservation::class)]
#[CoversClass(HumanAccountPolicy::class)]
final class FirstAdminTest extends TestCase
{
    private const string ADDRESS = 'first@example.test';

    /**
     * Proves the two committed operations use reserved identities and the complete managed catalog
     */
    public function testInitializesAndDispatchesCorrelatedOperations(): void
    {
        $email = EmailAddress::fromString(self::ADDRESS);
        $reservation = self::reservation();
        $at = new DateTimeImmutable('2026-12-02T15:00:00Z');
        $user = User::invite($reservation->userId, $email, $at);
        $users = $this->createStub(UserRepository::class);
        $users->method('getById')->willReturn(null, $user);
        $permissions = $this->createMock(PermissionRepository::class);
        $definitions = [];
        $permissions->expects($this->exactly(20))->method('add')->willReturnCallback(
            static function (Permission $permission) use (&$definitions): void {
                $definitions[$permission->getName()->toString()] = $permission->getTier();
            }
        );
        $roles = $this->createMock(RoleRepository::class);
        $stored = [];
        $roles->expects($this->exactly(2))->method('add')->willReturnCallback(
            static function (Role $role) use (&$stored): void {
                $stored[$role->getId()->toString()] = $role;
            }
        );
        $roles->method('getById')->willReturnCallback(static function (RoleId $id) use (&$stored): Role {
            return $stored[$id->toString()];
        });
        $audit = $this->createMock(AuditEvidenceRepository::class);
        $actions = [];
        $audit->expects($this->exactly(22))->method('add')->willReturnCallback(
            static function (AuditEvidence $evidence) use (&$actions): void {
                $action = $evidence->action()->value;
                $actions[$action] = ($actions[$action] ?? 0) + 1;
            }
        );
        $progress = $this->createMock(FirstAdminProgress::class);
        $progress->method('reserve')->willReturnCallback(
            static function (EmailAddress $identity, Closure $initialize) use ($reservation): FirstAdminReservation {
                self::assertSame(self::ADDRESS, $identity->canonical());
                $initialize();

                return $reservation;
            }
        );
        $progress->method('invited')->willReturn(true);
        $superAdminId = '01a132ed-a1d6-48d4-8ab3-ee366b77ee3c';
        $progress->expects($this->once())->method('complete')->with($reservation, self::callback(
            static fn(Role $role): bool => $role->getId()->toString() === $superAdminId
        ));
        $commands = $this->createMock(CommandBus::class);
        $sent = [];
        $commands->expects($this->exactly(2))->method('dispatch')->willReturnCallback(
            static function (CommandMessage $message) use (&$sent): void {
                $sent[] = $message;
            }
        );
        $clock = $this->createStub(Clock::class);
        $clock->method('now')->willReturn($at);
        $grants = $this->createStub(ActivationGrantRepository::class);
        $grants->method('getLatestByUserId')->willReturn(self::grant($user, $at));
        $policy = new HumanAccountPolicy($permissions, $roles, $audit);

        $subject = new CommandTester(new BootstrapFirstAdminCommand(
            new FirstAdmin($progress, $policy, $users, $grants, $commands, $clock),
            'data://text/plain,'.self::ADDRESS
        ));
        self::assertSame(Command::SUCCESS, $subject->execute(['--confirm' => true]));
        self::assertStringNotContainsString(self::ADDRESS, $subject->getDisplay());
        self::assertSame(PermissionTier::ADMIN_SAFE, $definitions['DELETE_OWN_SESSIONS']);
        self::assertSame(PermissionTier::SUPER_ADMIN_ONLY, $definitions['DELETE_SESSIONS']);
        self::assertArrayNotHasKey('DELETE_USERS', $definitions);
        self::assertCount(3, $stored[HumanAccountPolicy::ROLE_IDS['ROLE_USER']]->getPermissionIds());
        self::assertCount(20, $stored[HumanAccountPolicy::ROLE_IDS[Role::SUPER_ADMIN_NAME]]->getPermissionIds());
        self::assertSame(['permission.created' => 20, 'managed_role.created' => 2], $actions);
        self::assertSame($reservation->invite, $sent[0]->id());
        self::assertInstanceOf(InvitePendingUser::class, $invitation = $sent[0]->payload());
        self::assertSame($reservation->userId, $invitation->getUserId());
        self::assertSame($reservation->assign, $sent[1]->id());
        self::assertInstanceOf(AssignRoleToUser::class, $assignment = $sent[1]->payload());
        self::assertSame($reservation->userId, $assignment->getTargetUserId());
    }

    /**
     * Refuses a pre-existing address without adopting it or seeding policy
     */
    public function testDoesNotAdoptExistingAddress(): void
    {
        $at = new DateTimeImmutable();
        $email = EmailAddress::fromString(self::ADDRESS);
        $users = $this->createStub(UserRepository::class);
        $users->method('getByEmail')->willReturn(User::invite(UserId::generate(), $email, $at));
        $progress = $this->createStub(FirstAdminProgress::class);
        $progress->method('reserve')->willReturnCallback(static function (EmailAddress $email, Closure $initialize) {
            $initialize();

            return self::reservation();
        });
        $permissions = $this->createMock(PermissionRepository::class);
        $permissions->expects($this->never())->method('add');
        $subject = new FirstAdmin(
            $progress,
            new HumanAccountPolicy(
                $permissions,
                $this->createStub(RoleRepository::class),
                $this->createStub(AuditEvidenceRepository::class)
            ),
            $users,
            $this->createStub(ActivationGrantRepository::class),
            $this->createStub(CommandBus::class),
            $this->createStub(Clock::class)
        );
        $this->expectException(LogicException::class);
        $subject->invite($email);
    }

    /**
     * Requires CLI confirmation and reports failures without disclosing the address
     */
    public function testCliRequiresExplicitAdmission(): void
    {
        $progress = $this->createMock(FirstAdminProgress::class);
        $progress->expects($this->once())->method('reserve')
            ->willThrowException(new LogicException(self::ADDRESS));
        $subject = new FirstAdmin(
            $progress,
            new HumanAccountPolicy(
                $this->createStub(PermissionRepository::class),
                $this->createStub(RoleRepository::class),
                $this->createStub(AuditEvidenceRepository::class)
            ),
            $this->createStub(UserRepository::class),
            $this->createStub(ActivationGrantRepository::class),
            $this->createStub(CommandBus::class),
            $this->createStub(Clock::class)
        );
        $tester = new CommandTester(new BootstrapFirstAdminCommand($subject, 'data://text/plain,'.self::ADDRESS));
        self::assertSame(Command::INVALID, $tester->execute([]));
        self::assertSame(Command::FAILURE, $tester->execute(['--confirm' => true]));
        self::assertStringNotContainsString(self::ADDRESS, $tester->getDisplay());
        $tooLong = new CommandTester(new BootstrapFirstAdminCommand(
            $subject,
            'data://text/plain,'.str_repeat('a', 256)
        ));
        self::assertSame(Command::FAILURE, $tooLong->execute(['--confirm' => true]));
    }

    /**
     * Never dispatches new writes when persisted state is complete, unrelated or cannot be proven
     */
    #[DataProvider('persistedOutcomes')]
    public function testResumesOnlyVerifiedPendingIdentity(string $condition, ?string $error): void
    {
        $at = new DateTimeImmutable();
        $email = EmailAddress::fromString(self::ADDRESS);
        $reservation = self::reservation();
        $user = User::invite($reservation->userId, $email, $at);
        $roles = $this->createStub(RoleRepository::class);
        $policy = new HumanAccountPolicy($this->createStub(PermissionRepository::class), $roles, $this->createStub(
            AuditEvidenceRepository::class
        ));
        $seedRoles = $this->createMock(RoleRepository::class);
        $installed = null;
        $seedRoles->expects($this->exactly(2))->method('add')->willReturnCallback(
            static function (Role $role) use (&$installed): void {
                $installed = $role;
            }
        );
        new HumanAccountPolicy(
            $this->createStub(PermissionRepository::class),
            $seedRoles,
            $this->createStub(AuditEvidenceRepository::class)
        )->initialize($at, SystemId::generate());
        self::assertInstanceOf(Role::class, $installed);
        $roles->method('getById')->willReturn($condition === 'missing role' ? null : $installed);
        if (in_array($condition, ['assigned', 'changed assignments'], true)) {
            $user->assignRole($condition === 'assigned' ? $installed->getId() : RoleId::generate(), $at);
        }

        $progress = $this->createMock(FirstAdminProgress::class);
        $progress->method('reserve')->willReturn($condition === 'complete' ? new FirstAdminReservation(
            $reservation->userId,
            $reservation->invite,
            $reservation->assign,
            true
        ) : $reservation);
        $progress->method('invited')->willReturn($condition !== 'missing evidence');
        $progress->expects($this->exactly((int) ($condition === 'assigned')))->method('complete');
        $users = $this->createStub(UserRepository::class);
        $users->method('getById')->willReturn($user);
        $grants = $this->createStub(ActivationGrantRepository::class);
        $grants->method('getLatestByUserId')->willReturn(self::grant($user, $at));
        $commands = $this->createMock(CommandBus::class);
        $commands->expects($this->never())->method('dispatch');
        $subject = new FirstAdmin($progress, $policy, $users, $grants, $commands, $this->createStub(Clock::class));
        if ($error !== null) {
            $this->expectException(LogicException::class);
            $this->expectExceptionMessage($error);
        }

        $subject->invite($email);
    }

    /**
     * Defines relevant persisted states after previous bootstrap attempts
     *
     * @return iterable<string, array{string, ?string}>
     */
    public static function persistedOutcomes(): iterable
    {
        yield 'complete' => ['complete', null];
        yield 'assigned' => ['assigned', null];
        yield 'missing role' => ['missing role', 'Bootstrap policy is unavailable.'];
        yield 'missing evidence' => ['missing evidence', 'Reserved bootstrap invitation is not confirmed.'];
        yield 'changed assignments' => [
            'changed assignments',
            'Reserved bootstrap identity has unexpected assignments.'
        ];
    }

    /**
     * Creates the typed reserved identity and exact correlated message IDs
     */
    private static function reservation(): FirstAdminReservation
    {
        return new FirstAdminReservation(UserId::generate(), MessageId::generate(), MessageId::generate(), false);
    }

    /**
     * Creates an invitation from the reserved identity
     */
    private static function grant(User $user, DateTimeImmutable $at): ActivationGrant
    {
        return ActivationGrant::issue(
            ActivationOrigin::PRIVATE_INVITATION,
            $user->getId(),
            ActivationCredential::fromString(str_repeat('a', 64)),
            $at,
            $at->modify('+7 days'),
            $user->getEmail(),
            'synthetic-material'
        );
    }
}

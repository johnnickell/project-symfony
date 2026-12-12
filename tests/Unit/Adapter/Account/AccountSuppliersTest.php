<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Account;

use App\Adapter\Account\AccountClock;
use App\Adapter\Account\Credential\RandomActivationCredentialGenerator;
use App\Adapter\Account\Credential\RandomPasswordResetCredentialGenerator;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests local time and opaque credential suppliers
 */
#[CoversClass(AccountClock::class)]
#[CoversClass(RandomActivationCredentialGenerator::class)]
#[CoversClass(RandomPasswordResetCredentialGenerator::class)]
final class AccountSuppliersTest extends TestCase
{
    /**
     * Tests that account timestamps are current and use UTC
     */
    public function testClockUsesCurrentTimeInUtc(): void
    {
        $before = new DateTimeImmutable();
        $time = new AccountClock()->now();
        self::assertGreaterThanOrEqual($before, $time);
        self::assertLessThanOrEqual(new DateTimeImmutable(), $time);
        self::assertSame('UTC', $time->getTimezone()->getName());
    }

    /**
     * Tests that both credential suppliers return opaque values and do not reuse them
     */
    public function testCredentialsAreOpaqueAndNotReused(): void
    {
        $activation = new RandomActivationCredentialGenerator();
        $reset = new RandomPasswordResetCredentialGenerator();
        $inviteCode = $activation->generate()->toString();
        $resetCode = $reset->generate()->toString();
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $inviteCode);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $resetCode);
        self::assertNotSame($inviteCode, $activation->generate()->toString());
        self::assertNotSame($resetCode, $reset->generate()->toString());
    }
}

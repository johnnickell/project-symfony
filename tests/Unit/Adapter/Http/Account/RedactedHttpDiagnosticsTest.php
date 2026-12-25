<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Http\Account;

use App\Adapter\Http\Account\RedactedHttpDiagnostics;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Class RedactedHttpDiagnosticsTest
 */
#[CoversClass(RedactedHttpDiagnostics::class)]
final class RedactedHttpDiagnosticsTest extends TestCase
{
    /**
     * Keeps exception messages, context and causes out of the logger
     */
    public function testLogsOnlyFixedTextAndFailureType(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')
            ->with('HTTP request failed.', ['type' => RuntimeException::class]);
        $diagnostics = new RedactedHttpDiagnostics($logger);
        $cause = new RuntimeException('private cause');
        $diagnostics->report(new RuntimeException('private diagnostic', previous: $cause));
    }
}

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
     * Logs where the failure occurred without including exception text or raw stack frames
     */
    public function testLogsFailureTypeAndRedactedTrace(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $callLine = __LINE__ + 1;
        $failure = self::failure('private diagnostic');
        $logger->expects($this->once())->method('error')->with(
            'HTTP request failed ({type}) at {file}:{line}. Trace: {trace}',
            $this->callback(static function (array $context) use ($callLine, $failure): bool {
                self::assertSame(['type', 'file', 'line', 'trace'], array_keys($context));
                self::assertSame(RuntimeException::class, $context['type']);
                self::assertSame(basename(__FILE__), $context['file']);
                self::assertSame($failure->getLine(), $context['line']);
                $frames = explode(' <- ', $context['trace']);
                self::assertSame(basename(__FILE__).':'.$callLine, $frames[0]);
                self::assertCount(5, $frames);
                foreach ($frames as $frame) {
                    self::assertMatchesRegularExpression('/^(?:[a-zA-Z0-9_.-]+\.php)?:[0-9]+$/D', $frame);
                }

                return true;
            })
        );
        new RedactedHttpDiagnostics($logger)->report($failure);
    }

    /**
     * Supplies private diagnostic text and a nested cause that the logger must never see
     */
    private static function failure(string $message): RuntimeException
    {
        return new RuntimeException($message, previous: new RuntimeException('private cause'));
    }
}

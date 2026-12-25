<?php

declare(strict_types=1);

namespace App\Adapter\Http\Account;

use Fight\Common\Adapter\Http\Error\SafeHttpDiagnostics;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Class RedactedHttpDiagnostics
 */
final readonly class RedactedHttpDiagnostics implements SafeHttpDiagnostics
{
    /**
     * Constructs RedactedHttpDiagnostics
     */
    public function __construct(private LoggerInterface $logger)
    {
    }

    /**
     * @inheritDoc
     */
    public function report(Throwable $failure): void
    {
        $trace = array_map(
            static fn(array $frame): string => sprintf('%s:%d', basename($frame['file'] ?? ''), $frame['line'] ?? 0),
            array_slice($failure->getTrace(), 0, 5)
        );
        $this->logger->error('HTTP request failed ({type}) at {file}:{line}. Trace: {trace}', [
            'type'  => explode("\0", $failure::class, 2)[0],
            'file'  => basename($failure->getFile()),
            'line'  => $failure->getLine(),
            'trace' => implode(' <- ', $trace)
        ]);
    }
}

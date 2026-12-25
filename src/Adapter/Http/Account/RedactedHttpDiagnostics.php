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
        $this->logger->error('HTTP request failed.', ['type' => $failure::class]);
    }
}

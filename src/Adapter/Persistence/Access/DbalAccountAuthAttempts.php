<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Access;

use Doctrine\DBAL\Connection;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\Common\Application\Error\Exception\RateLimitExceeded;
use Fight\Common\Application\Error\Exception\ServiceUnavailable;
use RuntimeException;
use Throwable;

/**
 * Class DbalAccountAuthAttempts
 *
 * Records rolling admission on a connection separate from account transactions
 */
final readonly class DbalAccountAuthAttempts
{
    private const int WINDOW = 900;

    /**
     * Constructs DbalAccountAuthAttempts
     */
    public function __construct(private Connection $connection, private Clock $clock)
    {
    }

    /**
     * Updates all buckets together or denies without charging any of them
     *
     * @param non-empty-array<string, int> $buckets
     */
    public function consume(array $buckets, int $window = self::WINDOW): void
    {
        try {
            if ($this->connection->isTransactionActive()) {
                throw new RuntimeException('Admission requires an independent transaction.');
            }

            $now = $this->clock->now()->getTimestamp();
            $this->connection->executeStatement(
                <<<'SQL'
                    DELETE FROM authentication_attempt_buckets WHERE bucket IN (
                        SELECT bucket FROM authentication_attempt_buckets WHERE expires_at <= ?
                        ORDER BY expires_at, bucket LIMIT 32 FOR UPDATE SKIP LOCKED
                    )
                    SQL,
                [$now]
            );
            ksort($buckets, SORT_STRING);
            $this->connection->transactional(function (Connection $connection) use ($buckets, $now, $window): void {
                foreach ($buckets as $key => $limit) {
                    $json = $connection->fetchOne(
                        <<<'SQL'
                            INSERT INTO authentication_attempt_buckets (bucket, attempts, expires_at)
                            VALUES (?, '[]', ?)
                            ON CONFLICT (bucket) DO UPDATE SET bucket = EXCLUDED.bucket
                            RETURNING attempts
                            SQL,
                        [$key, $now]
                    );
                    $attempts = $this->activeAttempts($json, $now - $window);
                    if (count($attempts) >= $limit) {
                        $retry = max(1, min($window, $attempts[0] + $window - $now));

                        throw new RateLimitExceeded(retryDelaySeconds: $retry);
                    }

                    $attempts[] = $now;
                    $connection->update('authentication_attempt_buckets', [
                        'attempts'   => json_encode($attempts, JSON_THROW_ON_ERROR),
                        'expires_at' => max($attempts) + $window
                    ], ['bucket' => $key]);
                }
            });
        } catch (RateLimitExceeded $failure) {
            throw $failure;
        } catch (Throwable $failure) {
            throw new ServiceUnavailable(previous: $failure);
        }
    }

    /**
     * Validates stored counters and retains timestamps still in the window
     *
     * @return list<int>
     */
    private function activeAttempts(mixed $json, int $cutoff): array
    {
        $timestamps = is_string($json) ? json_decode($json, false, flags: JSON_THROW_ON_ERROR) : null;
        if (!is_array($timestamps) || count($timestamps) > 300) {
            throw new RuntimeException('Malformed account admission bucket.');
        }

        $active = [];
        foreach ($timestamps as $timestamp) {
            if (!is_int($timestamp) || $timestamp < 0) {
                throw new RuntimeException('Malformed account admission timestamp.');
            }

            if ($timestamp > $cutoff) {
                $active[] = $timestamp;
            }
        }

        sort($active, SORT_NUMERIC);

        return $active;
    }
}

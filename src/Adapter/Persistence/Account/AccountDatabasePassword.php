<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account;

use Closure;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use RuntimeException;
use SensitiveParameter;

/**
 * Class AccountDatabasePassword
 *
 * Loads the account database secret only when an account connection opens
 */
final readonly class AccountDatabasePassword implements Middleware
{
    /** @var Closure(string, int): (string|false) */
    private Closure $read;

    /**
     * Constructs AccountDatabasePassword
     *
     * @param string       $file Account database password path
     * @param Closure|null $read Bounded regular-file reader
     *
     * @phpstan-param (Closure(string, int): (string|false))|null $read
     */
    public function __construct(private string $file, ?Closure $read = null)
    {
        $this->read = $read ?? (static fn (string $file, int $length): string|false =>
            is_file($file) ? @file_get_contents($file, length: $length) : false);
    }

    /**
     * Wraps the driver to read the password before PDO opens the connection
     */
    public function wrap(Driver $driver): Driver
    {
        return new class ($driver, $this->file, $this->read) extends AbstractDriverMiddleware {
            /**
             * Constructs the account password driver
             *
             * @param Driver  $driver Wrapped Doctrine driver
             * @param string  $file   Account database password path
             * @param Closure $read   Bounded regular-file reader
             *
             * @phpstan-param Closure(string, int): (string|false) $read
             */
            public function __construct(
                Driver $driver,
                private readonly string $file,
                private readonly Closure $read
            ) {
                parent::__construct($driver);
            }

            /**
             * @inheritDoc
             */
            public function connect(#[SensitiveParameter] array $params): Connection
            {
                $value = ($this->read)($this->file, 4097);
                if ($value === false || strlen($value) > 4096 || trim($value) === '') {
                    throw new RuntimeException('Account database requires a readable private password file.');
                }

                $params['password'] = trim($value);

                return parent::connect($params);
            }
        };
    }
}

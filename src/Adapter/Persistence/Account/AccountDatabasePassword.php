<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account;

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
    /**
     * Constructs AccountDatabasePassword
     */
    public function __construct(private string $file)
    {
    }

    /**
     * Wraps the driver to read the password before PDO opens the connection
     */
    public function wrap(Driver $driver): Driver
    {
        return new class ($driver, $this->file) extends AbstractDriverMiddleware {
            /**
             * Configures the wrapped account driver
             */
            public function __construct(Driver $driver, private readonly string $file)
            {
                parent::__construct($driver);
            }

            /**
             * @inheritDoc
             */
            public function connect(#[SensitiveParameter] array $params): Connection
            {
                $value = is_file($this->file) ? @file_get_contents($this->file, length: 4097) : false;
                if ($value === false || strlen($value) > 4096 || trim($value) === '') {
                    throw new RuntimeException('Account database requires a readable private password file.');
                }

                $params['password'] = trim($value);

                return parent::connect($params);
            }
        };
    }
}

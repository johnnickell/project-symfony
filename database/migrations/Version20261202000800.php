<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Stores bounded, pseudonymous account admission windows
 */
final class Version20261202000800 extends AbstractMigration
{
    /**
     * @inheritDoc
     */
    public function isTransactional(): bool
    {
        return false;
    }

    /**
     * @inheritDoc
     */
    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->platform instanceof AbstractMySQLPlatform, 'Account admission requires MySQL.');
        $this->addSql(<<<'SQL'
            CREATE TABLE account_auth_attempt (
                bucket CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
                attempts JSON NOT NULL,
                expires_at BIGINT NOT NULL,
                INDEX account_auth_attempt_expiry (expires_at)
            ) ENGINE=InnoDB
            SQL);
    }

    /**
     * @inheritDoc
     */
    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE account_auth_attempt');
    }
}

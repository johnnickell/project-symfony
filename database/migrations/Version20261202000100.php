<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Class Version20261202000100
 *
 * Creates the restricted account audit store.
 */
final class Version20261202000100 extends AbstractMigration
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
        $this->abortIf(!$this->platform instanceof AbstractMySQLPlatform, 'The account store requires MySQL.');
        $this->addSql(<<<'SQL'
            CREATE TABLE account_audit (
                id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                evidence JSON NOT NULL,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB
            SQL);
    }
}

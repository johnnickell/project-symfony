<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Class Version20261202000700
 *
 * Retains the single authorized first administrator across independent package transactions
 */
final class Version20261202000700 extends AbstractMigration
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
        $this->abortIf(!$this->platform instanceof AbstractMySQLPlatform, 'Bootstrap storage requires MySQL.');
        $this->addSql(<<<'SQL'
            CREATE TABLE account_first_admin (
                id TINYINT NOT NULL PRIMARY KEY CHECK (id = 1),
                email VARBINARY(254) NOT NULL,
                user_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                invite_message CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                assign_message CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                completed BOOLEAN NOT NULL DEFAULT FALSE
            ) ENGINE=InnoDB
            SQL);
    }

    /**
     * @inheritDoc
     */
    public function down(Schema $schema): void
    {
        $this->abortIf(
            $this->connection->fetchOne('SELECT 1 FROM account_first_admin LIMIT 1') !== false,
            'Refusing to remove first administrator history.'
        );
        $this->addSql('DROP TABLE account_first_admin');
    }
}

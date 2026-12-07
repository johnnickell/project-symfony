<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Class Version20261202000400
 *
 * Stores the account catalog and a permanent record of used Role incarnations.
 */
final class Version20261202000400 extends AbstractMigration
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
        $this->abortIf(!$this->platform instanceof AbstractMySQLPlatform, 'The account catalog requires MySQL.');
        $this->abortIf(
            $this->connection->fetchOne(
                'SELECT 1 FROM account_user WHERE JSON_LENGTH(role_ids) <> 0 LIMIT 1'
            ) !== false,
            'Existing Role assignments need an authoritative catalog backfill.'
        );
        $this->addSql('CREATE TABLE account_catalog_fence (id TINYINT PRIMARY KEY) ENGINE=InnoDB');
        $this->addSql('INSERT INTO account_catalog_fence (id) VALUES (1)');
        $this->addSql('CREATE TABLE account_role_incarnation (id BINARY(36) PRIMARY KEY) ENGINE=InnoDB');
        $this->addSql(<<<'SQL'
            CREATE TABLE account_role (
                id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
                name VARBINARY(255) NOT NULL UNIQUE,
                managed BOOLEAN NOT NULL CHECK (managed IN (0, 1)),
                created_at DATETIME(6) NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                revision VARCHAR(46) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                permission_ids JSON NOT NULL CHECK (JSON_TYPE(permission_ids) = 'ARRAY'),
                KEY account_role_created (created_at, id)
            ) ENGINE=InnoDB
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE account_permission (
                id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
                name VARBINARY(255) NOT NULL UNIQUE,
                managed BOOLEAN NOT NULL CHECK (managed IN (0, 1)),
                tier VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                created_at DATETIME(6) NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                KEY account_permission_created (created_at, id)
            ) ENGINE=InnoDB
            SQL);
    }

    /**
     * @inheritDoc
     */
    public function down(Schema $schema): void
    {
        $this->abortIf(
            (int) $this->connection->fetchOne(
                'SELECT (SELECT COUNT(*) FROM account_role_incarnation) + (SELECT COUNT(*) FROM account_permission)'
            ) !== 0,
            'Refusing to drop catalog definitions or used Role incarnations.'
        );
        $this->addSql('DROP TABLE account_role, account_permission, account_role_incarnation, account_catalog_fence');
    }
}

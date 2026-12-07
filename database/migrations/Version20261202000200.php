<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Class Version20261202000200
 *
 * Stores refresh session authority and the index of all issued credential digests.
 */
final class Version20261202000200 extends AbstractMigration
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
            CREATE TABLE account_refresh_session (
                id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                user_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                credential_digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                used_digests JSON NOT NULL,
                created_at DATETIME(6) NOT NULL,
                last_activity_at DATETIME(6) NOT NULL,
                idle_expires_at DATETIME(6) NOT NULL,
                absolute_expires_at DATETIME(6) NOT NULL,
                authentication_version BIGINT NOT NULL,
                remembered BOOLEAN NOT NULL,
                revision BIGINT NOT NULL,
                revoked BOOLEAN NOT NULL,
                PRIMARY KEY (id),
                KEY account_refresh_session_owner (user_id, revoked, idle_expires_at)
            ) ENGINE=InnoDB
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE account_refresh_digest (
                digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                session_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                PRIMARY KEY (digest),
                FOREIGN KEY (session_id) REFERENCES account_refresh_session (id)
            ) ENGINE=InnoDB
            SQL);
    }
}

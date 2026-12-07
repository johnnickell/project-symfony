<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Class Version20261202000300
 *
 * Stores Human identities and their shared canonical and reserved email namespace.
 */
final class Version20261202000300 extends AbstractMigration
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
        $this->abortIf(
            (int) $this->connection->fetchOne('SELECT COUNT(*) FROM account_refresh_session') !== 0,
            'Existing sessions have no authoritative User backfill. Do not discard them to run this migration.'
        );
        $this->addSql(<<<'SQL'
            CREATE TABLE account_user (
                id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                email VARBINARY(254) NOT NULL,
                pending_email VARBINARY(254) NULL,
                state VARCHAR(18) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                password_hash VARBINARY(255) NULL,
                authentication_version BIGINT NOT NULL,
                auth_revision BIGINT NOT NULL,
                canonical_revision BIGINT NOT NULL,
                reservation_revision BIGINT NOT NULL,
                assignment_revision BIGINT NOT NULL,
                role_ids JSON NOT NULL,
                created_at DATETIME(6) NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                PRIMARY KEY (id),
                KEY account_user_created (created_at, id)
            ) ENGINE=InnoDB
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE account_user_email_claim (
                email VARBINARY(254) NOT NULL,
                user_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                PRIMARY KEY (email),
                FOREIGN KEY (user_id) REFERENCES account_user (id)
            ) ENGINE=InnoDB
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE account_refresh_session ADD CONSTRAINT account_refresh_session_user_fk
            FOREIGN KEY (user_id) REFERENCES account_user (id)
            SQL);
    }

    /**
     * @inheritDoc
     */
    public function down(Schema $schema): void
    {
        $this->abortIf(
            (int) $this->connection->fetchOne('SELECT COUNT(*) FROM account_user') !== 0,
            'Refusing to drop the account identity store while it holds Users.'
        );
        $this->addSql('ALTER TABLE account_refresh_session DROP FOREIGN KEY account_refresh_session_user_fk');
        $this->addSql('DROP TABLE account_user_email_claim');
        $this->addSql('DROP TABLE account_user');
    }
}

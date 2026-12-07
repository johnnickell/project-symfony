<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Class Version20261202000500
 *
 * Retains reset authority history while allowing recoverable ciphertext to be erased.
 */
final class Version20261202000500 extends AbstractMigration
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
        $this->abortIf(!$this->platform instanceof AbstractMySQLPlatform, 'Reset grant storage requires MySQL.');
        $this->addSql(<<<'SQL'
            CREATE TABLE account_password_reset (
                generation BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
                user_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                delivery_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
                credential_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
                authentication_version BIGINT NOT NULL CHECK (authentication_version >= 1),
                canonical_revision BIGINT NOT NULL CHECK (canonical_revision >= 0),
                revision BIGINT NOT NULL CHECK (revision >= 0),
                email VARBINARY(254) NOT NULL,
                expires_at DATETIME(6) NOT NULL,
                consumed_at DATETIME(6) NULL,
                revoked_at DATETIME(6) NULL,
                ciphertext BLOB NULL,
                due_at DATETIME(6) NOT NULL,
                status VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                claim_token CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
                claimed_at DATETIME(6) NULL,
                lease_until DATETIME(6) NULL,
                attempt_count BIGINT NOT NULL CHECK (attempt_count >= 0),
                last_attempt_at DATETIME(6) NULL,
                last_outcome_at DATETIME(6) NULL,
                last_failure VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NULL,
                FOREIGN KEY (user_id) REFERENCES account_user (id),
                KEY account_reset_latest (user_id, generation),
                KEY account_reset_expiry (expires_at, delivery_id),
                CHECK (consumed_at IS NULL OR revoked_at IS NULL),
                CHECK ((consumed_at IS NULL AND revoked_at IS NULL) OR ciphertext IS NULL)
            ) ENGINE=InnoDB
            SQL);
    }

    /**
     * @inheritDoc
     */
    public function down(Schema $schema): void
    {
        $this->abortIf(
            $this->connection->fetchOne('SELECT 1 FROM account_password_reset LIMIT 1') !== false,
            'Refusing to drop password-reset authority or credential history.'
        );
        $this->addSql('DROP TABLE account_password_reset');
    }
}

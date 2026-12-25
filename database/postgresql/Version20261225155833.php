<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Creates the PostgreSQL account store for a fresh installation
 */
final class Version20261225155833 extends AbstractMigration
{
    /**
     * @inheritDoc
     */
    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->platform instanceof PostgreSQLPlatform, 'The account store requires PostgreSQL.');
        $this->abortIf(
            $this->connection->fetchOne(<<<'SQL'
                SELECT 1 FROM pg_catalog.pg_tables
                WHERE schemaname = current_schema() AND tablename <> 'doctrine_migration_versions' LIMIT 1
                SQL) !== false,
            'The PostgreSQL account migration requires a fresh schema.'
        );
        $this->addSql(<<<'SQL'
            CREATE TABLE account_user (
                id VARCHAR(36) COLLATE "C" NOT NULL,
                email VARCHAR(254) COLLATE "C" NOT NULL,
                pending_email VARCHAR(254) COLLATE "C" NULL,
                state VARCHAR(18) COLLATE "C" NOT NULL,
                password_hash VARCHAR(255) COLLATE "C" NULL,
                authentication_version BIGINT NOT NULL,
                auth_revision BIGINT NOT NULL,
                canonical_revision BIGINT NOT NULL,
                reservation_revision BIGINT NOT NULL,
                assignment_revision BIGINT NOT NULL,
                role_ids JSONB NOT NULL,
                created_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL,
                updated_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL,
                PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE INDEX account_user_created ON account_user (created_at, id)');
        $this->addSql(<<<'SQL'
            CREATE TABLE account_user_email_claim (
                email VARCHAR(254) COLLATE "C" NOT NULL,
                user_id VARCHAR(36) COLLATE "C" NOT NULL,
                PRIMARY KEY (email),
                FOREIGN KEY (user_id) REFERENCES account_user (id)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE account_audit (
                id VARCHAR(36) COLLATE "C" NOT NULL,
                evidence JSONB NOT NULL,
                PRIMARY KEY (id)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE account_refresh_session (
                id VARCHAR(36) COLLATE "C" NOT NULL,
                user_id VARCHAR(36) COLLATE "C" NOT NULL,
                credential_digest VARCHAR(64) COLLATE "C" NOT NULL,
                used_digests JSONB NOT NULL,
                created_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL,
                last_activity_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL,
                idle_expires_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL,
                absolute_expires_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL,
                authentication_version BIGINT NOT NULL,
                remembered SMALLINT NOT NULL CHECK (remembered IN (0, 1)),
                revision BIGINT NOT NULL,
                revoked SMALLINT NOT NULL CHECK (revoked IN (0, 1)),
                PRIMARY KEY (id),
                CONSTRAINT account_refresh_session_user_fk FOREIGN KEY (user_id) REFERENCES account_user (id)
            )
            SQL);
        $this->addSql('CREATE INDEX account_refresh_session_owner ON account_refresh_session (user_id, revoked, idle_expires_at)');
        $this->addSql(<<<'SQL'
            CREATE TABLE account_refresh_digest (
                digest VARCHAR(64) COLLATE "C" NOT NULL,
                session_id VARCHAR(36) COLLATE "C" NOT NULL,
                PRIMARY KEY (digest),
                FOREIGN KEY (session_id) REFERENCES account_refresh_session (id)
            )
            SQL);
        $this->addSql('CREATE TABLE account_catalog_fence (id SMALLINT PRIMARY KEY CHECK (id = 1))');
        $this->addSql('INSERT INTO account_catalog_fence (id) VALUES (1)');
        $this->addSql('CREATE TABLE account_role_incarnation (id VARCHAR(36) COLLATE "C" PRIMARY KEY)');
        $this->addSql(<<<'SQL'
            CREATE TABLE account_role (
                id VARCHAR(36) COLLATE "C" PRIMARY KEY,
                name VARCHAR(255) COLLATE "C" NOT NULL UNIQUE,
                managed SMALLINT NOT NULL CHECK (managed IN (0, 1)),
                created_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL,
                updated_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL,
                revision VARCHAR(46) COLLATE "C" NOT NULL,
                permission_ids JSONB NOT NULL CHECK (jsonb_typeof(permission_ids) = 'array')
            )
            SQL);
        $this->addSql('CREATE INDEX account_role_created ON account_role (created_at, id)');
        $this->addSql(<<<'SQL'
            CREATE TABLE account_permission (
                id VARCHAR(36) COLLATE "C" PRIMARY KEY,
                name VARCHAR(255) COLLATE "C" NOT NULL UNIQUE,
                managed SMALLINT NOT NULL CHECK (managed IN (0, 1)),
                tier VARCHAR(16) COLLATE "C" NOT NULL,
                created_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL,
                updated_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL
            )
            SQL);
        $this->addSql('CREATE INDEX account_permission_created ON account_permission (created_at, id)');
        $this->addSql(<<<'SQL'
            CREATE TABLE account_password_reset (
                generation BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                id VARCHAR(36) COLLATE "C" NOT NULL UNIQUE,
                user_id VARCHAR(36) COLLATE "C" NOT NULL,
                delivery_id VARCHAR(36) COLLATE "C" NOT NULL UNIQUE,
                credential_hash VARCHAR(64) COLLATE "C" NOT NULL UNIQUE,
                authentication_version BIGINT NOT NULL CHECK (authentication_version >= 1),
                canonical_revision BIGINT NOT NULL CHECK (canonical_revision >= 0),
                revision BIGINT NOT NULL CHECK (revision >= 0),
                email VARCHAR(254) COLLATE "C" NOT NULL,
                expires_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL,
                consumed_at TIMESTAMP(6) WITHOUT TIME ZONE NULL,
                revoked_at TIMESTAMP(6) WITHOUT TIME ZONE NULL,
                ciphertext TEXT NULL,
                due_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL,
                status VARCHAR(24) COLLATE "C" NOT NULL,
                claim_token VARCHAR(36) COLLATE "C" NULL,
                claimed_at TIMESTAMP(6) WITHOUT TIME ZONE NULL,
                lease_until TIMESTAMP(6) WITHOUT TIME ZONE NULL,
                attempt_count BIGINT NOT NULL CHECK (attempt_count >= 0),
                last_attempt_at TIMESTAMP(6) WITHOUT TIME ZONE NULL,
                last_outcome_at TIMESTAMP(6) WITHOUT TIME ZONE NULL,
                last_failure VARCHAR(24) COLLATE "C" NULL,
                FOREIGN KEY (user_id) REFERENCES account_user (id),
                CHECK (consumed_at IS NULL OR revoked_at IS NULL),
                CHECK ((consumed_at IS NULL AND revoked_at IS NULL) OR ciphertext IS NULL)
            )
            SQL);
        $this->addSql('CREATE INDEX account_reset_latest ON account_password_reset (user_id, generation)');
        $this->addSql('CREATE INDEX account_reset_expiry ON account_password_reset (expires_at, delivery_id)');
        $this->addSql(<<<'SQL'
            CREATE TABLE account_activation (
                generation BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                id VARCHAR(36) COLLATE "C" NOT NULL UNIQUE,
                user_id VARCHAR(36) COLLATE "C" NOT NULL,
                delivery_id VARCHAR(36) COLLATE "C" NOT NULL UNIQUE,
                credential_hash VARCHAR(64) COLLATE "C" NOT NULL,
                origin VARCHAR(24) COLLATE "C" NOT NULL,
                revision BIGINT NOT NULL CHECK (revision >= 0),
                email VARCHAR(254) COLLATE "C" NOT NULL,
                expires_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL,
                consumed_at TIMESTAMP(6) WITHOUT TIME ZONE NULL,
                revoked_at TIMESTAMP(6) WITHOUT TIME ZONE NULL,
                ciphertext TEXT NULL,
                due_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL,
                status VARCHAR(24) COLLATE "C" NOT NULL,
                claim_token VARCHAR(36) COLLATE "C" NULL,
                claimed_at TIMESTAMP(6) WITHOUT TIME ZONE NULL,
                lease_until TIMESTAMP(6) WITHOUT TIME ZONE NULL,
                attempt_count BIGINT NOT NULL CHECK (attempt_count >= 0),
                last_attempt_at TIMESTAMP(6) WITHOUT TIME ZONE NULL,
                last_outcome_at TIMESTAMP(6) WITHOUT TIME ZONE NULL,
                last_failure VARCHAR(24) COLLATE "C" NULL,
                FOREIGN KEY (user_id) REFERENCES account_user (id),
                CONSTRAINT account_activation_digest UNIQUE (user_id, credential_hash),
                CHECK (origin IN ('private_invitation', 'registration')),
                CHECK (consumed_at IS NULL OR revoked_at IS NULL),
                CHECK ((consumed_at IS NULL AND revoked_at IS NULL) OR ciphertext IS NULL)
            )
            SQL);
        $this->addSql('CREATE INDEX account_activation_latest ON account_activation (user_id, generation)');
        $this->addSql('CREATE INDEX account_activation_expiry ON account_activation (expires_at, delivery_id)');
        $this->addSql(<<<'SQL'
            CREATE TABLE account_first_admin (
                id SMALLINT NOT NULL PRIMARY KEY CHECK (id = 1),
                email VARCHAR(254) COLLATE "C" NOT NULL,
                user_id VARCHAR(36) COLLATE "C" NOT NULL,
                invite_message VARCHAR(36) COLLATE "C" NOT NULL,
                assign_message VARCHAR(36) COLLATE "C" NOT NULL,
                completed BOOLEAN NOT NULL DEFAULT FALSE
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE account_auth_attempt (
                bucket VARCHAR(64) COLLATE "C" NOT NULL PRIMARY KEY,
                attempts JSONB NOT NULL,
                expires_at BIGINT NOT NULL
            )
            SQL);
        $this->addSql('CREATE INDEX account_auth_attempt_expiry ON account_auth_attempt (expires_at, bucket)');
    }

    /**
     * @inheritDoc
     */
    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Keep account data and authority history.');
    }
}

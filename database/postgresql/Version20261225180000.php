<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Install the atomic Super Admin bootstrap record and activation marker.';
    }

    public function up(Schema $schema): void
    {
        // Exclude the staged procedure before deciding whether this store can switch.
        $this->connection->executeStatement('LOCK TABLE first_admin_bootstraps IN ACCESS EXCLUSIVE MODE');
        $this->abortIf(
            $this->connection->fetchOne('SELECT id FROM first_admin_bootstraps LIMIT 1') !== false,
            'Atomic bootstrap cutover requires a store without legacy first administrator attempts.'
        );

        $this->addSql('ALTER TABLE activation_grants ADD bootstrap BOOLEAN NOT NULL DEFAULT FALSE');
        $this->addSql('ALTER TABLE activation_grants ALTER COLUMN bootstrap DROP DEFAULT');
        $this->addSql("ALTER TABLE activation_grants ADD CHECK (NOT bootstrap OR origin = 'private_invitation')");
        $this->addSql(<<<'SQL'
            CREATE TABLE bootstrap_evidence (
                id SMALLINT PRIMARY KEY CHECK (id = 1),
                system_id UUID NOT NULL,
                user_id UUID NOT NULL,
                activation_delivery_id UUID NOT NULL,
                occurred_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL
            )
            SQL);
        $this->addSql('DROP TABLE first_admin_bootstraps');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Keep permanent bootstrap evidence.');
    }
}

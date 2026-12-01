<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create heating_stat table for climate entity history';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE heating_stat (id INT AUTO_INCREMENT NOT NULL, entity_id VARCHAR(190) NOT NULL, ts DATETIME NOT NULL, temperature DOUBLE PRECISION DEFAULT NULL, setpoint DOUBLE PRECISION DEFAULT NULL, hvac_mode VARCHAR(32) DEFAULT NULL, hvac_action VARCHAR(32) DEFAULT NULL, INDEX idx_heating_stat_entity_ts (entity_id, ts), INDEX idx_heating_stat_ts (ts), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE heating_stat');
    }
}

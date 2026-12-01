<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Track delivered actuator energy (kWh) in heating_stat';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE heating_stat ADD energy_kwh DOUBLE PRECISION DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE heating_stat DROP energy_kwh');
    }
}

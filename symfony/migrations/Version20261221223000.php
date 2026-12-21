<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261221223000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute les températures cible et de fond de cuve au chauffe-eau';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE water_heater_stat ADD target_temperature DOUBLE PRECISION DEFAULT NULL, ADD bottom_temperature DOUBLE PRECISION DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE water_heater_stat DROP target_temperature, DROP bottom_temperature');
    }
}

<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Convert solar_stat.production from raw Tuya values to watts';
    }

    public function up(Schema $schema): void
    {
        // The Tuya cloud returns unscaled values (scale 2, raw / 100). The
        // local collector push now stores watts directly; convert the legacy
        // cloud rows once so the whole column is homogeneous.
        $this->addSql('UPDATE solar_stat SET production = production / 100');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('UPDATE solar_stat SET production = production * 100');
    }
}

<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Ajoute l'index idx_solar_stat_ts sur solar_stat (ts) : les scans par plage
 * de dates (prévision journalière, ~28 jours lus par exécution) feraient
 * sinon un full scan d'une table de plusieurs années d'échantillons.
 */
final class Version20261216094500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute l\'index idx_solar_stat_ts sur solar_stat (ts)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE INDEX idx_solar_stat_ts ON solar_stat (ts)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_solar_stat_ts ON solar_stat');
    }
}
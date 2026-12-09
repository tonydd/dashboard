<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the snapshot size of camera events for the media budget';
    }

    public function up(Schema $schema): void
    {
        // Taille du cliché stockée en base : le budget d'espace média somme
        // clichés et vidéos sans parcourir le volume à chaque contrôle.
        $this->addSql('ALTER TABLE camera_event ADD snapshot_bytes INT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE camera_event DROP snapshot_bytes');
    }
}

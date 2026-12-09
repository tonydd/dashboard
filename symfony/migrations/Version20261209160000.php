<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the WebM rendition of camera event clips';
    }

    public function up(Schema $schema): void
    {
        // Le WebM compressé remplace le MP4 d'origine sur le serveur : le clip
        // source reste sur l'appareil, seule la version légère est conservée.
        $this->addSql(
            'ALTER TABLE camera_event '
            .'ADD webm_path VARCHAR(255) DEFAULT NULL, '
            .'ADD webm_bytes INT DEFAULT NULL',
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE camera_event DROP webm_path, DROP webm_bytes');
    }
}

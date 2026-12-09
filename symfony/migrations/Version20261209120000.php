<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create camera_event: motion incidents with snapshot and clip metadata';
    }

    public function up(Schema $schema): void
    {
        // Les médias (JPEG, MP4) vivent sur le volume CAMERA_MEDIA_PATH : la
        // table ne garde que les chemins relatifs et les métadonnées.
        $this->addSql(
            'CREATE TABLE camera_event ('
            .'id INT AUTO_INCREMENT NOT NULL, '
            .'camera VARCHAR(60) NOT NULL, '
            .'detected_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', '
            .'confidence DOUBLE PRECISION NOT NULL, '
            .'snapshot_path VARCHAR(255) DEFAULT NULL, '
            .'clip_path VARCHAR(255) DEFAULT NULL, '
            .'clip_duration_ms INT DEFAULT NULL, '
            .'clip_bytes INT DEFAULT NULL, '
            .'created_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', '
            .'INDEX idx_camera_event_detected (detected_at), '
            .'INDEX idx_camera_event_camera_detected (camera, detected_at), '
            .'PRIMARY KEY(id)'
            .') DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE camera_event');
    }
}

<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130092000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create server_stat table for 7-day server metrics and CPU temperature history';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE server_stat (id INT AUTO_INCREMENT NOT NULL, recorded_at DATETIME NOT NULL, cpu_temp_celsius DOUBLE PRECISION DEFAULT NULL, cpu_load1m DOUBLE PRECISION DEFAULT NULL, memory_used_percent INT DEFAULT NULL, swap_used_percent INT DEFAULT NULL, docker_swap_bytes BIGINT DEFAULT NULL, INDEX idx_server_stat_recorded_at (recorded_at), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE server_stat');
    }
}

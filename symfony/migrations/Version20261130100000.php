<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add extended server metrics to server_stat: network IO, GPU, PHP process count, opcache';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE server_stat
            ADD network_rx_bytes BIGINT DEFAULT NULL,
            ADD network_tx_bytes BIGINT DEFAULT NULL,
            ADD gpu_temp_celsius DOUBLE PRECISION DEFAULT NULL,
            ADD gpu_load_percent DOUBLE PRECISION DEFAULT NULL,
            ADD php_process_count INT DEFAULT NULL,
            ADD opcache_used_bytes BIGINT DEFAULT NULL,
            ADD opcache_hit_rate DOUBLE PRECISION DEFAULT NULL
        ');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE server_stat
            DROP COLUMN network_rx_bytes,
            DROP COLUMN network_tx_bytes,
            DROP COLUMN gpu_temp_celsius,
            DROP COLUMN gpu_load_percent,
            DROP COLUMN php_process_count,
            DROP COLUMN opcache_used_bytes,
            DROP COLUMN opcache_hit_rate
        ');
    }
}

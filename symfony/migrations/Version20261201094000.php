<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201094000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Deduplicate key_value rows and enforce a unique key_name';
    }

    public function up(Schema $schema): void
    {
        // Keep the oldest row per key: production had 7 copies of
        // water_quality created by concurrent scheduler handlers.
        $this->addSql('DELETE k1 FROM key_value k1 JOIN key_value k2 ON k1.key_name = k2.key_name AND k1.id > k2.id');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_KEY_VALUE_KEY_NAME ON key_value (key_name)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX UNIQ_KEY_VALUE_KEY_NAME ON key_value');
    }
}

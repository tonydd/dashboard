<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Ajoute la colonne chat_message.sources (sources web du mode recherche :
 * JSON [{id, title, url}], null hors recherche).
 */
final class Version20261204173704 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute chat_message.sources (sources web utilisées (citations))';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE chat_message ADD sources JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE chat_message DROP sources');
    }
}

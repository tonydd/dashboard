<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Ajoute la colonne chat_message.level (niveau de génération local :
 * fast|standard|deep, défaut standard).
 */
final class Version20261204173332 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute chat_message.level (niveau rapide/standard/avancé)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE chat_message ADD level VARCHAR(10) DEFAULT 'standard' NOT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE chat_message DROP level');
    }
}

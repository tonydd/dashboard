<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Suppression du mode « Rapide » (niveau fast) du Minichat : les messages
 * existants repassent en niveau standard (mode Recherche).
 */
final class Version20261205110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Minichat: migrate chat_message level fast to standard (mode rapide supprimé)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('UPDATE chat_message SET level = \'standard\' WHERE level = \'fast\'');
    }

    public function down(Schema $schema): void
    {
        // Non réversible : on ne peut pas distinguer les anciens messages
        // « fast » de ceux nativement « standard ».
        $this->addSql('SELECT 1');
    }
}

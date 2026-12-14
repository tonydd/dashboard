<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Garde-fou anti-boucle du sweep de mémoire : compteur de tentatives de résumé.
 *
 * Un message dont le résumé échoue (backend LLM indisponible, profil à
 * raisonnement qui laisse `content` vide, JSON non parsable) reste
 * `summary IS NULL` et était donc réélu à chaque tick du sweep, indéfiniment :
 * le handler Messenger avale l'exception, rien ne marquait l'abandon. Le
 * compteur persiste le nombre d'échecs ; le sweep écarte les messages au
 * plafond (ChatMessageRepository::MAX_SUMMARY_ATTEMPTS).
 */
final class Version20261214233000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Count failed summarize attempts on chat_message so the memory sweep can stop retrying a message';
    }

    public function up(Schema $schema): void
    {
        // Les messages existants repartent à 0 : ils n'ont jamais été comptés.
        $this->addSql('ALTER TABLE chat_message ADD summary_attempts SMALLINT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE chat_message DROP summary_attempts');
    }
}

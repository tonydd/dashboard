<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store the payloads sent to the LLM middleware on the assistant message';
    }

    public function up(Schema $schema): void
    {
        // Corps exactement envoyés au middleware pendant la génération (liste
        // JSON, un élément par appel : [{model, messages, max_tokens, …}]),
        // affichés par le web et les clients natifs. Null hors génération
        // locale ou pour les messages antérieurs.
        $this->addSql('ALTER TABLE chat_message ADD middleware_payload JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE chat_message DROP middleware_payload');
    }
}

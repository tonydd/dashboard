<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208090446 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Delete the Minichat system prompt overrides (prompts are fixed in code now)';
    }

    public function up(Schema $schema): void
    {
        // Les prompts système du Minichat ne sont plus éditables depuis l'admin
        // « Chat IA » : les surcharges stockées en KeyValue ne sont plus lues
        // (elles figeaient d'anciennes consignes, ex. liste de sources).
        $this->addSql(
            'DELETE FROM key_value WHERE key_name IN ('
            ."'chat_prompt_planning', "
            ."'chat_prompt_planning_followup', "
            ."'chat_prompt_synthesis_standard', "
            ."'chat_prompt_synthesis_deep', "
            ."'chat_prompt_synthesis_standard_direct', "
            ."'chat_prompt_synthesis_deep_direct', "
            ."'chat_prompt_investigation_assessment', "
            ."'chat_prompt_investigation_synthesis', "
            ."'chat_prompt_investigation_clarify', "
            ."'chat_prompt_assistant_tools', "
            ."'chat_prompt_assistant_answer'"
            .')',
        );
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(true, 'The deleted prompt overrides were local edits of prompts that are now fixed in code and must not be restored automatically.');
    }
}

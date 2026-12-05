<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Profil utilisateur persistant du Minichat : une ligne par utilisateur,
 * consolidée par le LLM local à chaque summarize (faits durables +
 * préférences), injectée dans le prompt système à chaque requête.
 */
final class Version20261205135339 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Minichat: create chat_user_profile table (user memory/profile)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE chat_user_profile (id INT AUTO_INCREMENT NOT NULL, user_id INT NOT NULL, profile LONGTEXT DEFAULT NULL, updated_at DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\', UNIQUE INDEX UNIQ_27B1DD84A76ED395 (user_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE chat_user_profile ADD CONSTRAINT FK_27B1DD84A76ED395 FOREIGN KEY (user_id) REFERENCES dashboard_user (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE chat_user_profile DROP FOREIGN KEY FK_CHAT_USER_PROFILE_USER_ID');
        $this->addSql('DROP TABLE chat_user_profile');
    }
}

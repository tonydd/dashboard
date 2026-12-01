<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create Web Push devices, reminders, rules and delivery state';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE push_device (id INT AUTO_INCREMENT NOT NULL, installation_id VARCHAR(64) NOT NULL, credential_hash VARCHAR(64) NOT NULL, name VARCHAR(120) NOT NULL, endpoint LONGTEXT NOT NULL, endpoint_hash VARCHAR(64) NOT NULL, public_key VARCHAR(255) NOT NULL, auth_token VARCHAR(255) NOT NULL, subscription_keys_hash VARCHAR(64) NOT NULL, content_encoding VARCHAR(32) NOT NULL, active TINYINT(1) NOT NULL, created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', updated_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', UNIQUE INDEX uniq_push_device_installation (installation_id), UNIQUE INDEX uniq_push_device_endpoint (endpoint_hash), UNIQUE INDEX uniq_push_device_subscription_keys (subscription_keys_hash), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
        $this->addSql("CREATE TABLE notification_reminder (id INT AUTO_INCREMENT NOT NULL, title VARCHAR(120) NOT NULL, message LONGTEXT NOT NULL, enabled TINYINT(1) NOT NULL, target_all TINYINT(1) NOT NULL, next_due_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)', cron_expression VARCHAR(120) DEFAULT NULL, recurrence JSON DEFAULT NULL, ends_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)', status VARCHAR(32) DEFAULT NULL, created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', updated_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', INDEX idx_notification_reminder_due (enabled, next_due_at), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
        $this->addSql('CREATE TABLE notification_reminder_target (notification_reminder_id INT NOT NULL, push_device_id INT NOT NULL, INDEX IDX_ECC5280FC1C8D34 (notification_reminder_id), INDEX IDX_ECC5280F1F7E2FD3 (push_device_id), PRIMARY KEY(notification_reminder_id, push_device_id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql("CREATE TABLE notification_rule (id INT AUTO_INCREMENT NOT NULL, name VARCHAR(120) NOT NULL, title VARCHAR(120) NOT NULL, message LONGTEXT NOT NULL, enabled TINYINT(1) NOT NULL, target_all TINYINT(1) NOT NULL, source VARCHAR(64) NOT NULL, `condition` JSON NOT NULL, repeat_interval_seconds INT DEFAULT NULL, previous_match TINYINT(1) DEFAULT NULL, previous_subject VARCHAR(255) DEFAULT NULL, last_sent_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)', created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', updated_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', INDEX idx_notification_rule_enabled (enabled), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
        $this->addSql('CREATE TABLE notification_rule_target (notification_rule_id INT NOT NULL, push_device_id INT NOT NULL, INDEX IDX_85EEC2D615089E6 (notification_rule_id), INDEX IDX_85EEC2D1F7E2FD3 (push_device_id), PRIMARY KEY(notification_rule_id, push_device_id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql("CREATE TABLE notification_occurrence (id INT AUTO_INCREMENT NOT NULL, occurrence_key VARCHAR(64) NOT NULL, source_type VARCHAR(32) NOT NULL, title VARCHAR(120) NOT NULL, message LONGTEXT NOT NULL, url VARCHAR(255) NOT NULL, created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', INDEX idx_notification_occurrence_created (created_at), UNIQUE INDEX uniq_notification_occurrence_key (occurrence_key), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
        $this->addSql("CREATE TABLE notification_delivery (id INT AUTO_INCREMENT NOT NULL, occurrence_id INT NOT NULL, device_id INT NOT NULL, status VARCHAR(32) NOT NULL, attempts INT NOT NULL, available_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', claim_token VARCHAR(64) DEFAULT NULL, claimed_until DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)', finished_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)', error_code VARCHAR(64) DEFAULT NULL, INDEX idx_notification_delivery_pending (status, available_at), INDEX idx_notification_delivery_claim (status, claimed_until), UNIQUE INDEX uniq_notification_delivery_target (occurrence_id, device_id), INDEX IDX_6291D4B530572FAC (occurrence_id), INDEX IDX_6291D4B594A4C7D4 (device_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
        $this->addSql('ALTER TABLE notification_reminder_target ADD CONSTRAINT FK_ECC5280FC1C8D34 FOREIGN KEY (notification_reminder_id) REFERENCES notification_reminder (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE notification_reminder_target ADD CONSTRAINT FK_ECC5280F1F7E2FD3 FOREIGN KEY (push_device_id) REFERENCES push_device (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE notification_rule_target ADD CONSTRAINT FK_85EEC2D615089E6 FOREIGN KEY (notification_rule_id) REFERENCES notification_rule (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE notification_rule_target ADD CONSTRAINT FK_85EEC2D1F7E2FD3 FOREIGN KEY (push_device_id) REFERENCES push_device (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE notification_delivery ADD CONSTRAINT FK_6291D4B530572FAC FOREIGN KEY (occurrence_id) REFERENCES notification_occurrence (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE notification_delivery ADD CONSTRAINT FK_6291D4B594A4C7D4 FOREIGN KEY (device_id) REFERENCES push_device (id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE notification_delivery');
        $this->addSql('DROP TABLE notification_reminder_target');
        $this->addSql('DROP TABLE notification_rule_target');
        $this->addSql('DROP TABLE notification_occurrence');
        $this->addSql('DROP TABLE notification_reminder');
        $this->addSql('DROP TABLE notification_rule');
        $this->addSql('DROP TABLE push_device');
    }
}

<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Import the 2026 and 2027 Soultz-sous-Forêts waste collection calendars';
    }

    public function up(Schema $schema): void
    {
        // SMICTOM Nord Alsace, Hohwiller – Soultz-sous-Forêts calendars:
        // https://smictom-nord67.com/wp-content/uploads/2025/11/01.pdf
        // https://smictom-nord67.com/wp-content/uploads/2026/11/01-hohwiller-soultz-sous-forets.pdf
        $collections = [
            'household' => [
                '2026-01-14', '2026-01-28', '2026-02-11', '2026-02-25', '2026-03-11', '2026-03-25',
                '2026-04-09', '2026-04-22', '2026-05-06', '2026-05-20', '2026-06-03', '2026-06-17',
                '2026-07-01', '2026-07-16', '2026-07-29', '2026-08-12', '2026-08-26', '2026-09-09',
                '2026-09-23', '2026-10-07', '2026-10-21', '2026-11-04', '2026-11-18', '2026-12-02',
                '2026-12-16', '2026-12-30',
                '2027-01-13', '2027-01-27', '2027-02-10', '2027-02-24', '2027-03-10', '2027-03-24',
                '2027-04-07', '2027-04-21', '2027-05-05', '2027-05-20', '2027-06-02', '2027-06-16',
                '2027-06-30', '2027-07-15', '2027-07-28', '2027-08-11', '2027-08-25', '2027-09-08',
                '2027-09-22', '2027-10-06', '2027-10-20', '2027-11-04', '2027-11-17', '2027-12-01',
                '2027-12-15', '2027-12-29',
            ],
            'recycling' => [
                '2026-01-09', '2026-01-23', '2026-02-06', '2026-02-20', '2026-03-06', '2026-03-20',
                '2026-04-04', '2026-04-17', '2026-05-02', '2026-05-16', '2026-05-30', '2026-06-12',
                '2026-06-26', '2026-07-10', '2026-07-24', '2026-08-07', '2026-08-21', '2026-09-04',
                '2026-09-18', '2026-10-02', '2026-10-16', '2026-10-30', '2026-11-14', '2026-11-27',
                '2026-12-11', '2026-12-24',
                '2027-01-08', '2027-01-22', '2027-02-05', '2027-02-19', '2027-03-05', '2027-03-19',
                '2027-04-03', '2027-04-16', '2027-04-30', '2027-05-14', '2027-05-28', '2027-06-11',
                '2027-06-25', '2027-07-09', '2027-07-23', '2027-08-06', '2027-08-20', '2027-09-03',
                '2027-09-17', '2027-10-01', '2027-10-15', '2027-10-29', '2027-11-13', '2027-11-26',
                '2027-12-10', '2027-12-24',
            ],
        ];
        $this->addSql(
            'INSERT INTO key_value (key_name, value, updated_at) VALUES (?, ?, NOW()) ON DUPLICATE KEY UPDATE key_name = key_name',
            ['waste_collections', json_encode($collections, JSON_THROW_ON_ERROR)],
        );
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(true, 'The waste calendar may have been updated since the import and must not be deleted automatically.');
    }
}

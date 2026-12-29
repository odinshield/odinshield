<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261228092207 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '#386: vulnerability_occurrence.status_until + status_reason (risk acceptance / deferral with expiry).';
    }

    public function up(Schema $schema): void
    {
        // Existing Accepted/Deferred occurrences keep NULL on purpose — no invented date; the
        // dashboard lists them as "no expiry date" until a person sets one.
        $this->addSql('ALTER TABLE vulnerability_occurrence ADD status_until DATE DEFAULT NULL');
        $this->addSql('ALTER TABLE vulnerability_occurrence ADD status_reason TEXT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE vulnerability_occurrence DROP status_until');
        $this->addSql('ALTER TABLE vulnerability_occurrence DROP status_reason');
    }
}

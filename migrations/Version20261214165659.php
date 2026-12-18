<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * #390 — `software.eol_date` means "end of security updates" and is a calendar day.
 *
 * PostgreSQL casts TIMESTAMP to DATE by dropping the time, so every value keeps its calendar day.
 * A time other than midnight only came from the removed successor action "Mark EOL", which wrote
 * the moment of the action; `odinshield:software:eol-check` lists those rows afterwards.
 */
final class Version20261214165659 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '#390: software.eol_date TIMESTAMP → DATE.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE software ALTER eol_date TYPE DATE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE software ALTER eol_date TYPE TIMESTAMP(0) WITHOUT TIME ZONE');
    }
}

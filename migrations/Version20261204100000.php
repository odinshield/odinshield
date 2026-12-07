<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * #364 — imported values in the shape the edit form returns.
 *
 * The importer wrote `mitigation` with a trailing line break and `discovered_at` with a time of
 * day; the form trims the one and stores the other at midnight, so the first unchanged save of an
 * imported vulnerability logged both fields as changed. Plain SQL on purpose: the audit trail must
 * not record this alignment. The displayed date stays the same — the column has no zone and the
 * app shows the date part of the stored value.
 */
final class Version20261204100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '#364: trim vulnerability.mitigation and cut discovered_at to the start of its day, without audit entries.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("UPDATE vulnerability SET mitigation = NULLIF(regexp_replace(mitigation, '^\\s+|\\s+$', '', 'g'), '') WHERE mitigation ~ '^\\s|\\s$'");
        $this->addSql("UPDATE vulnerability SET discovered_at = date_trunc('day', discovered_at) WHERE discovered_at <> date_trunc('day', discovered_at)");
    }

    public function down(Schema $schema): void
    {
        // Nothing to restore: the removed whitespace and times of day carried no information.
    }
}

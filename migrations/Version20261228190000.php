<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261228190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '#443: forget skipped CSAF ledger records so interim documents are read on the next run.';
    }

    public function up(Schema $schema): void
    {
        // Until #443 every non-final document was recorded as `skipped` — `interim` ones included,
        // 52 of 90 Siemens documents on one instance. A record without a newer feed stamp is never
        // read again, so these are dropped: the next run finds no record and reads them. Skipped
        // records carry no doc id/version, so nothing else depends on them; drafts among them are
        // simply skipped again.
        $this->addSql("DELETE FROM csaf_document_record WHERE outcome = 'skipped'");
    }

    public function down(Schema $schema): void
    {
        // Nothing to restore: the next run records the drafts again, and re-skipping interim
        // documents is the bug this migration ends.
    }
}

<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * #351 — the CSAF ledger's instants become `timestamptz`. The old columns carried no zone but were
 * always written as UTC (`CsafDocumentRecord::utc()`), so `AT TIME ZONE 'UTC'` turns every stored
 * value into the same instant, whatever the session time zone is. Doctrine read them back in the
 * PHP time zone; with `Europe/Berlin` every record looked older than its feed stamp and stayed
 * pending forever.
 */
final class Version20261130124325 extends AbstractMigration
{
    private const array COLUMNS = ['feed_updated', 'handled_at', 'content_changed_at'];

    public function getDescription(): string
    {
        return '#351: csaf_document_record instants as timestamptz (stored values are UTC).';
    }

    public function up(Schema $schema): void
    {
        foreach (self::COLUMNS as $column) {
            $this->addSql(\sprintf("ALTER TABLE csaf_document_record ALTER %1\$s TYPE TIMESTAMP(0) WITH TIME ZONE USING %1\$s AT TIME ZONE 'UTC'", $column));
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::COLUMNS as $column) {
            $this->addSql(\sprintf("ALTER TABLE csaf_document_record ALTER %1\$s TYPE TIMESTAMP(0) WITHOUT TIME ZONE USING %1\$s AT TIME ZONE 'UTC'", $column));
        }
    }
}

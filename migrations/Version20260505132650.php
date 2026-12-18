<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260505132650 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add Software.predecessor (self-ref FK) and Software.supersededAt for version-lineage workflow.';
    }

    public function up(Schema $schema): void
    {
        // On a fresh install the software table does not exist yet — the consolidated baseline
        // migration (Version20260506112912) runs later and creates it with all columns included;
        // older databases already have the columns. Both cases run without SQL instead of
        // skipIf(): Doctrine records a migration without SQL as executed, a skipped one never,
        // which left this version pending on every instance (#372).
        if (!$this->softwareTableExists()) {
            $this->write('software table absent — consolidated migration will create it with all columns.');

            return;
        }
        if ($this->predecessorColumnExists()) {
            $this->write('Column software.predecessor_id already exists — nothing to add.');

            return;
        }

        $this->addSql('ALTER TABLE software ADD superseded_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE software ADD predecessor_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE software ADD CONSTRAINT FK_77D068CF68C90015 FOREIGN KEY (predecessor_id) REFERENCES software (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_77D068CF68C90015 ON software (predecessor_id)');
    }

    public function down(Schema $schema): void
    {
        // Rolling back past the baseline has already dropped the table.
        if (!$this->softwareTableExists() || !$this->predecessorColumnExists()) {
            return;
        }

        $this->addSql('ALTER TABLE software DROP CONSTRAINT FK_77D068CF68C90015');
        $this->addSql('DROP INDEX IDX_77D068CF68C90015');
        $this->addSql('ALTER TABLE software DROP superseded_at');
        $this->addSql('ALTER TABLE software DROP predecessor_id');
    }

    private function softwareTableExists(): bool
    {
        return (bool) $this->connection->fetchOne(
            "SELECT 1 FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = 'software'"
        );
    }

    private function predecessorColumnExists(): bool
    {
        return (bool) $this->connection->fetchOne(
            "SELECT 1 FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'software' AND column_name = 'predecessor_id'"
        );
    }
}

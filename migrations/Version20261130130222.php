<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * #354 — documents the last CSAF run handled that the ledger, read back, still holds pending (a
 * loop like #351). Null until the first run after the update.
 */
final class Version20261130130222 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '#354: csaf_provider_state.unsettled_documents (ledger self-check).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE csaf_provider_state ADD unsettled_documents INT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE csaf_provider_state DROP unsettled_documents');
    }
}

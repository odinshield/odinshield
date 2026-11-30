<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * #358 — documents of the last CSAF run that did not match their published `.sha512`/`.sha256`.
 * Null until the first run after the update.
 */
final class Version20261130131224 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '#358: csaf_provider_state.hash_mismatches (document hash check).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE csaf_provider_state ADD hash_mismatches INT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE csaf_provider_state DROP hash_mismatches');
    }
}

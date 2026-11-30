<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * #358 — documents of the last CSAF run whose OpenPGP signature did not verify. Null until the
 * first run after the update.
 */
final class Version20261130131839 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '#358: csaf_provider_state.signature_failures (document signature check).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE csaf_provider_state ADD signature_failures INT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE csaf_provider_state DROP signature_failures');
    }
}

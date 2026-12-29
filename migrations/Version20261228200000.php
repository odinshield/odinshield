<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261228200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '#414: csaf_provider_state.source — which list registered a CSAF provider.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE csaf_provider_state ADD source VARCHAR(32) DEFAULT NULL');
        // The BSI's own feed is the one direct provider. The rest learn their source on the next
        // run from the aggregator that lists them; a provider no configured list names (added by
        // hand before 2.5.0) keeps NULL — there is no way to tell it apart afterwards.
        $this->addSql("UPDATE csaf_provider_state SET source = 'bsi' WHERE provider_key = 'bsi_wid'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE csaf_provider_state DROP source');
    }
}

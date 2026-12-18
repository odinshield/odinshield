<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * #396 — audit tables in the shape auditor-doctrine-provider 1.4 expects.
 *
 * The provider now declares `diffs` and `extra_data` as JSONB on PostgreSQL and adds a
 * (blame_user, blame_id) index for the user filter. JSONB does not keep the key order of a diff;
 * the timeline and the CSV export sort fields by the entity's mapping order instead
 * (AuditDiffOrder), which is the order the provider wrote them in.
 */
final class Version20261214100750 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '#396: audit tables diffs/extra_data JSON → JSONB, index on (blame_user, blame_id).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE asset_group_audit ALTER diffs TYPE JSONB');
        $this->addSql('ALTER TABLE asset_group_audit ALTER extra_data TYPE JSONB');
        $this->addSql('CREATE INDEX blame_user_blame_id_85fc813e1e26c41d693ed43998d65e64_idx ON asset_group_audit (blame_user, blame_id)');
        $this->addSql('ALTER TABLE asset_type_audit ALTER diffs TYPE JSONB');
        $this->addSql('ALTER TABLE asset_type_audit ALTER extra_data TYPE JSONB');
        $this->addSql('CREATE INDEX blame_user_blame_id_4fc882eb15f5cb7e5fc9f30433f86f7d_idx ON asset_type_audit (blame_user, blame_id)');
        $this->addSql('ALTER TABLE software_audit ALTER diffs TYPE JSONB');
        $this->addSql('ALTER TABLE software_audit ALTER extra_data TYPE JSONB');
        $this->addSql('CREATE INDEX blame_user_blame_id_2854e61bc0b440c203b7474d4682843b_idx ON software_audit (blame_user, blame_id)');
        $this->addSql('ALTER TABLE user_audit ALTER diffs TYPE JSONB');
        $this->addSql('ALTER TABLE user_audit ALTER extra_data TYPE JSONB');
        $this->addSql('CREATE INDEX blame_user_blame_id_e06395edc291d0719bee26fd39a32e8a_idx ON user_audit (blame_user, blame_id)');
        $this->addSql('ALTER TABLE user_group_audit ALTER diffs TYPE JSONB');
        $this->addSql('ALTER TABLE user_group_audit ALTER extra_data TYPE JSONB');
        $this->addSql('CREATE INDEX blame_user_blame_id_a4bc8ab25a6837c0f34558522af8b8c8_idx ON user_group_audit (blame_user, blame_id)');
        $this->addSql('ALTER TABLE vendor_audit ALTER diffs TYPE JSONB');
        $this->addSql('ALTER TABLE vendor_audit ALTER extra_data TYPE JSONB');
        $this->addSql('CREATE INDEX blame_user_blame_id_15479fb5e5135195f2fd56c351cfb2b8_idx ON vendor_audit (blame_user, blame_id)');
        $this->addSql('ALTER TABLE vulnerability_audit ALTER diffs TYPE JSONB');
        $this->addSql('ALTER TABLE vulnerability_audit ALTER extra_data TYPE JSONB');
        $this->addSql('CREATE INDEX blame_user_blame_id_8b2982e45f89f3046170f784e2168367_idx ON vulnerability_audit (blame_user, blame_id)');
        $this->addSql('ALTER TABLE vulnerability_occurrence_audit ALTER diffs TYPE JSONB');
        $this->addSql('ALTER TABLE vulnerability_occurrence_audit ALTER extra_data TYPE JSONB');
        $this->addSql('CREATE INDEX blame_user_blame_id_ed5ed1f18857bae99cf970ebc381604e_idx ON vulnerability_occurrence_audit (blame_user, blame_id)');
    }

    public function down(Schema $schema): void
    {
        // Back to JSON keeps the content; the key order JSONB dropped does not come back.
        $this->addSql('DROP INDEX blame_user_blame_id_85fc813e1e26c41d693ed43998d65e64_idx');
        $this->addSql('ALTER TABLE asset_group_audit ALTER diffs TYPE JSON');
        $this->addSql('ALTER TABLE asset_group_audit ALTER extra_data TYPE JSON');
        $this->addSql('DROP INDEX blame_user_blame_id_4fc882eb15f5cb7e5fc9f30433f86f7d_idx');
        $this->addSql('ALTER TABLE asset_type_audit ALTER diffs TYPE JSON');
        $this->addSql('ALTER TABLE asset_type_audit ALTER extra_data TYPE JSON');
        $this->addSql('DROP INDEX blame_user_blame_id_2854e61bc0b440c203b7474d4682843b_idx');
        $this->addSql('ALTER TABLE software_audit ALTER diffs TYPE JSON');
        $this->addSql('ALTER TABLE software_audit ALTER extra_data TYPE JSON');
        $this->addSql('DROP INDEX blame_user_blame_id_e06395edc291d0719bee26fd39a32e8a_idx');
        $this->addSql('ALTER TABLE user_audit ALTER diffs TYPE JSON');
        $this->addSql('ALTER TABLE user_audit ALTER extra_data TYPE JSON');
        $this->addSql('DROP INDEX blame_user_blame_id_a4bc8ab25a6837c0f34558522af8b8c8_idx');
        $this->addSql('ALTER TABLE user_group_audit ALTER diffs TYPE JSON');
        $this->addSql('ALTER TABLE user_group_audit ALTER extra_data TYPE JSON');
        $this->addSql('DROP INDEX blame_user_blame_id_15479fb5e5135195f2fd56c351cfb2b8_idx');
        $this->addSql('ALTER TABLE vendor_audit ALTER diffs TYPE JSON');
        $this->addSql('ALTER TABLE vendor_audit ALTER extra_data TYPE JSON');
        $this->addSql('DROP INDEX blame_user_blame_id_8b2982e45f89f3046170f784e2168367_idx');
        $this->addSql('ALTER TABLE vulnerability_audit ALTER diffs TYPE JSON');
        $this->addSql('ALTER TABLE vulnerability_audit ALTER extra_data TYPE JSON');
        $this->addSql('DROP INDEX blame_user_blame_id_ed5ed1f18857bae99cf970ebc381604e_idx');
        $this->addSql('ALTER TABLE vulnerability_occurrence_audit ALTER diffs TYPE JSON');
        $this->addSql('ALTER TABLE vulnerability_occurrence_audit ALTER extra_data TYPE JSON');
    }
}

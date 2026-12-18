<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260506000001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Rename ROLE_ASSET_OWNER to ROLE_HARDWARE_OWNER in user.roles JSON column.';
    }

    public function up(Schema $schema): void
    {
        // On a fresh install the user table does not exist yet — the consolidated migration creates
        // it. Run without SQL instead of skipIf(): Doctrine records a migration without SQL as
        // executed, a skipped one never (#372).
        if (!$this->userTableExists()) {
            $this->write('user table absent — consolidated migration will create it.');

            return;
        }

        // Idempotent UPDATE — safe to re-run; WHERE clause ensures no-op if already renamed.
        $this->addSql(<<<'SQL'
            UPDATE "user"
            SET roles = (
                SELECT json_agg(
                    CASE elem::text
                        WHEN '"ROLE_ASSET_OWNER"' THEN to_json('ROLE_HARDWARE_OWNER'::text)
                        ELSE elem
                    END
                )
                FROM json_array_elements(roles) AS elem
            )
            WHERE roles::text LIKE '%ROLE_ASSET_OWNER%'
        SQL);
    }

    public function down(Schema $schema): void
    {
        // Rolling back past the baseline has already dropped the table.
        if (!$this->userTableExists()) {
            return;
        }

        $this->addSql(<<<'SQL'
            UPDATE "user"
            SET roles = (
                SELECT json_agg(
                    CASE elem::text
                        WHEN '"ROLE_HARDWARE_OWNER"' THEN to_json('ROLE_ASSET_OWNER'::text)
                        ELSE elem
                    END
                )
                FROM json_array_elements(roles) AS elem
            )
            WHERE roles::text LIKE '%ROLE_HARDWARE_OWNER%'
        SQL);
    }

    private function userTableExists(): bool
    {
        return (bool) $this->connection->fetchOne(
            "SELECT 1 FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = 'user'"
        );
    }
}

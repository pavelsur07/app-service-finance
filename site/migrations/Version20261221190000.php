<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Право «Самовыкупы» системным шаблонам с доступом к маркетплейсам — тем же уровнем, что «Маркетплейсы»
 * (как в `SystemCompanyRoles::definitions()`): «Менеджер маркетплейсов» — запись, «Менеджер по продажам» — чтение.
 * До права «Самовыкупы» отметки были доступны им через «Маркетплейсы». «Финансист» — без права. Обратимо: down убирает ключ.
 */
final class Version20261221190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Grant self_buyouts to system company roles Marketplace manager (write) and Sales manager (read)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            UPDATE company_role SET permissions = (permissions::jsonb || '{"self_buyouts":"write"}'::jsonb)::json
            WHERE company_id IS NULL AND id IN ('00000000-0000-4000-8000-000000000004')
            SQL);
        $this->addSql(<<<'SQL'
            UPDATE company_role SET permissions = (permissions::jsonb || '{"self_buyouts":"read"}'::jsonb)::json
            WHERE company_id IS NULL AND id IN ('00000000-0000-4000-8000-000000000005')
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            UPDATE company_role SET permissions = (permissions::jsonb - 'self_buyouts')::json
            WHERE company_id IS NULL AND id IN ('00000000-0000-4000-8000-000000000004', '00000000-0000-4000-8000-000000000005')
            SQL);
    }
}

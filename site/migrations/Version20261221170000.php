<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Право «Самовыкупы» (`Module::SELF_BUYOUTS`): системные шаблоны «Владелец» и «Полный доступ» получают запись —
 * как в `SystemCompanyRoles::definitions()` (все модули). Прочие шаблоны — без права: данные чувствительные, владелец
 * выдаёт его своим шаблоном. Обратимо: down убирает ключ.
 */
final class Version20261221170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Grant self_buyouts:write to system company roles Owner and Full access';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            UPDATE company_role SET permissions = (permissions::jsonb || '{"self_buyouts":"write"}'::jsonb)::json
            WHERE company_id IS NULL AND id IN ('00000000-0000-4000-8000-000000000001', '00000000-0000-4000-8000-000000000002')
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            UPDATE company_role SET permissions = (permissions::jsonb - 'self_buyouts')::json
            WHERE company_id IS NULL AND id IN ('00000000-0000-4000-8000-000000000001', '00000000-0000-4000-8000-000000000002')
            SQL);
    }
}

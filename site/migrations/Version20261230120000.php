<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ozon: штрафы трёх кабинетов в отдельной статье с ноября 2026, без переоткрытия документов';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            DO $transfer$
            DECLARE
                tenant record;
                line record;
                posting record;
                period_key text;
                codes text[] := ARRAY[
                    'ozon_penalty_undeliverable', 'ozon_fines_prohibited_products', 'ozon_fines_shipment_delay',
                    'ozon_fines_shipment_delay_rated', 'ozon_fines_shipment_delay_rated_cancelled',
                    'ozon_fines_cancellation', 'ozon_fines_incomplete', 'ozon_fines_wrong_item',
                    'ozon_fines_customer_complaint', 'ozon_defect_rate_shipment_delay',
                    'ozon_defect_rate_incomplete', 'ozon_defect_rate_wrong_item',
                    'ozon_defect_rate_cancellation', 'ozon_defect_rate_fine'
                ];
            BEGIN
                -- Отпечатки UUID трёх согласованных seller-подключений. Остальные компании не участвуют.
                FOR tenant IN
                    SELECT c.id AS cid, c.finance_lock_before, src.id AS old_id, dst.id AS new_id
                    FROM marketplace_connections mc
                    JOIN companies c ON c.id = mc.company_id
                    LEFT JOIN pl_categories src ON src.company_id = c.id AND src.code = 'OPEX_WH_MP_DEDUCTIONS'
                        AND src.flow = 'EXPENSE' AND src.type = 'LEAF_INPUT'
                    LEFT JOIN pl_categories dst ON dst.company_id = c.id AND dst.code = 'OPEX_WH_PENALTIES'
                        AND dst.flow = 'EXPENSE' AND dst.type = 'LEAF_INPUT'
                    WHERE mc.connection_type = 'seller' AND mc.marketplace = 'ozon'
                      AND md5(mc.id::text) IN ('615d99e0e36568f5bb0ce5cdf2fd2176',
                          '5eee52623edfd3374eab2de85151d963', '124f5f64809f1342e3597561668030ab')
                    ORDER BY c.id
                LOOP
                    IF tenant.old_id IS NULL OR tenant.new_id IS NULL THEN
                        RAISE EXCEPTION 'Missing expense category for Ozon fines';
                    END IF;
                    PERFORM pg_advisory_xact_lock(hashtextextended('mpp_rule:' || tenant.cid, 0));
                    FOREACH period_key IN ARRAY ARRAY['2026-11', '2026-12'] LOOP
                        PERFORM pg_advisory_xact_lock(hashtext('marketplace_month_close:' || tenant.cid || ':ozon:' || period_key));
                        PERFORM pg_advisory_xact_lock(hashtext('pl_monthly_snapshot'), hashtext(tenant.cid || ':' || period_key));
                    END LOOP;

                    INSERT INTO mpp_rule (id, company_id, kind, channel, valid_from, pl_category_id, origin, template_version, updated_at)
                    SELECT gen_random_uuid(), tenant.cid, 'fine', 'ozon', DATE '2026-11-01', tenant.new_id, 'preset', 3, now()
                    WHERE NOT EXISTS (SELECT 1 FROM mpp_rule WHERE company_id = tenant.cid AND kind = 'fine'
                        AND channel = 'ozon' AND origin = 'custom')
                    ON CONFLICT (company_id, kind, channel, source_type, valid_from) DO NOTHING;

                    -- Группировка закрытия: документ × категория × знак. Суммы и текст сверяем вместе.
                    FOR line IN
                        SELECT c.document_id, d.date::date AS day, k.name ||
                            CASE WHEN c.operation_type = 'storno' THEN ' [сторно]' ELSE '' END AS label,
                            sum(abs(c.amount)) * CASE WHEN c.operation_type = 'storno' THEN -1 ELSE 1 END AS delta
                        FROM marketplace_costs c
                        JOIN marketplace_cost_categories k ON k.company_id = c.company_id AND k.id = c.category_id
                        JOIN marketplace_cost_pl_mappings m ON m.company_id = c.company_id AND m.cost_category_id = k.id
                        JOIN documents d ON d.company_id = c.company_id AND d.id = c.document_id
                        WHERE c.company_id = tenant.cid AND c.marketplace = 'ozon' AND k.marketplace = 'ozon'
                          AND k.code = ANY(codes) AND m.include_in_pl AND m.is_negative AND m.pl_category_id = tenant.old_id
                          AND c.cost_date >= DATE '2026-11-01' AND c.cost_date < DATE '2027-01-01'
                          AND d.date >= DATE '2026-11-01' AND d.date < DATE '2027-01-01'
                          AND d.source = 'marketplace_ozon' AND d.stream = 'costs' AND d.type = 'marketplace_pl'
                          AND d.status = 'ACTIVE' AND d.deleted_at IS NULL
                        GROUP BY c.document_id, d.date, k.id, k.name, c.operation_type
                        HAVING sum(abs(c.amount)) > 0
                        ORDER BY d.date, c.document_id, k.id, c.operation_type
                    LOOP
                        IF line.day <= tenant.finance_lock_before THEN
                            RAISE EXCEPTION 'Ozon fines period is locked';
                        END IF;
                        SELECT o.id, coalesce(o.project_direction_id, d.project_direction_id) AS project,
                               coalesce(o.responsibility_center_id, d.responsibility_center_id) AS center
                        INTO STRICT posting
                        FROM document_operations o JOIN documents d ON d.id = o.document_id
                        WHERE d.company_id = tenant.cid AND d.id = line.document_id AND o.category_id = tenant.old_id
                          AND o.amount = -line.delta
                          AND regexp_replace(o.comment, '^\[Оперативное закрытие [0-9.]+ [0-9:]+\] ', '') = line.label
                        FOR UPDATE OF o, d;

                        UPDATE document_operations SET category_id = tenant.new_id WHERE id = posting.id;
                        UPDATE pl_daily_totals SET amount_expense = amount_expense - line.delta, updated_at = now()
                        WHERE company_id = tenant.cid AND pl_category_id = tenant.old_id AND date = line.day
                          AND project_direction_id = posting.project AND responsibility_center_id IS NOT DISTINCT FROM posting.center;
                        IF NOT FOUND THEN
                            RAISE EXCEPTION 'Missing Ozon fines register row';
                        END IF;
                        INSERT INTO pl_daily_totals (id, company_id, pl_category_id, date, project_direction_id,
                            responsibility_center_id, amount_income, amount_expense, created_at, updated_at)
                        VALUES (gen_random_uuid(), tenant.cid, tenant.new_id, line.day, posting.project,
                            posting.center, 0, line.delta, now(), now())
                        ON CONFLICT (company_id, pl_category_id, date, project_direction_id,
                            (coalesce(responsibility_center_id, '00000000-0000-0000-0000-000000000000'::uuid)))
                        WHERE pl_category_id IS NOT NULL DO UPDATE
                        SET amount_expense = pl_daily_totals.amount_expense + excluded.amount_expense, updated_at = now();

                        -- Снимок может отставать от регистра. Переносим только дельту, сохраняя итог снимка.
                        period_key := to_char(line.day, 'YYYY-MM');
                        UPDATE pl_monthly_snapshots SET amount_expense = amount_expense - line.delta, updated_at = now()
                        WHERE company_id = tenant.cid AND period = period_key AND pl_category_id = tenant.old_id;
                        IF FOUND THEN
                            INSERT INTO pl_monthly_snapshots (id, company_id, pl_category_id, period, amount_income, amount_expense, updated_at)
                            VALUES (gen_random_uuid(), tenant.cid, tenant.new_id, period_key, 0, line.delta, now())
                            ON CONFLICT (company_id, pl_category_id, period) DO UPDATE
                            SET amount_expense = pl_monthly_snapshots.amount_expense + excluded.amount_expense, updated_at = now();
                        END IF;
                    END LOOP;

                    UPDATE marketplace_cost_pl_mappings m SET pl_category_id = tenant.new_id, updated_at = now()
                    FROM marketplace_cost_categories k
                    WHERE m.company_id = tenant.cid AND k.company_id = m.company_id AND k.id = m.cost_category_id
                      AND k.marketplace = 'ozon' AND k.code = ANY(codes)
                      AND m.include_in_pl AND m.is_negative AND m.pl_category_id = tenant.old_id;
                END LOOP;
            END
            $transfer$
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Невозможно отличить перенесённые штрафы от изначально настроенных.');
    }
}

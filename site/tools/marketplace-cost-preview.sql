WITH scope AS (
    SELECT CAST(:company_id AS uuid) AS company_id, CAST(:marketplace AS text) AS mp,
           make_date(CAST(:year AS integer), 1, 1) AS start_date
), periods AS (
    SELECT s.company_id, s.mp, m.day::date AS month_start,
           h.stage_costs_status AS stage, h.stage_costs_closed_at AS closed_at,
           h.stage_costs_pl_document_ids::jsonb AS expected,
           EXISTS (
               SELECT 1 FROM marketplace_connections mc
               JOIN project_directions p ON p.company_id = mc.company_id
                   AND p.id::text = mc.settings->>'project_direction_id'
               WHERE mc.company_id = s.company_id AND mc.marketplace = s.mp AND mc.connection_type = 'seller'
           ) AS configured
    FROM scope s
    CROSS JOIN LATERAL generate_series(s.start_date::timestamp, s.start_date + interval '11 months', interval '1 month') m(day)
    LEFT JOIN marketplace_month_closes h ON h.company_id = s.company_id AND h.marketplace = s.mp
        AND h.year = extract(year FROM m.day)::int AND h.month = extract(month FROM m.day)::int
    WHERE s.mp IN ('ozon', 'wildberries')
), docs AS (
    SELECT p.month_start, d.id, count(o.id) AS operations, sum(-o.amount) AS amount,
           sum(-o.amount) FILTER (WHERE coalesce(o.project_direction_id, d.project_direction_id) IS NULL) AS missing,
           count(o.id) FILTER (WHERE coalesce(o.project_direction_id, d.project_direction_id) IS NULL) AS missing_rows
    FROM periods p
    JOIN documents d ON d.company_id = p.company_id AND d.date >= p.month_start
        AND d.date < p.month_start + interval '1 month'
        AND d.source = CASE p.mp WHEN 'ozon' THEN 'marketplace_ozon' ELSE 'marketplace_wb' END
        AND d.stream = 'costs' AND d.type = 'marketplace_pl' AND d.status = 'ACTIVE' AND d.deleted_at IS NULL
    LEFT JOIN document_operations o ON o.document_id = d.id
    GROUP BY p.month_start, d.id
), costs AS (
    SELECT p.month_start, c.document_id, count(*) FILTER (WHERE c.document_id IS NULL AND m.include_in_pl AND m.pl_category_id IS NOT NULL) AS free_rows,
           count(*) FILTER (WHERE m.id IS NULL OR (m.include_in_pl AND m.pl_category_id IS NULL)) AS undecided,
           count(*) FILTER (WHERE NOT m.include_in_pl) AS excluded,
           count(*) FILTER (WHERE c.created_at > p.closed_at AND c.document_id IS NULL) AS late_rows,
           sum(abs(c.amount) * CASE WHEN c.operation_type = 'storno' THEN -1 ELSE 1 END * CASE WHEN m.is_negative THEN 1 ELSE -1 END)
               FILTER (WHERE m.include_in_pl AND m.pl_category_id IS NOT NULL) AS amount
    FROM periods p
    JOIN marketplace_costs c ON c.company_id = p.company_id AND c.marketplace = p.mp
        AND c.cost_date >= p.month_start AND c.cost_date < p.month_start + interval '1 month'
    LEFT JOIN marketplace_cost_pl_mappings m ON m.company_id = c.company_id AND m.cost_category_id = c.category_id
    GROUP BY p.month_start, c.document_id
), comparison AS (
    SELECT coalesce(d.month_start, c.month_start) AS month_start, d.id,
           d.amount AS document_amount, d.missing, d.missing_rows, c.free_rows, c.undecided, c.excluded, c.late_rows,
           CASE WHEN c.document_id IS NOT NULL THEN c.amount END AS linked,
           CASE WHEN c.document_id IS NULL THEN c.amount END AS unlinked,
           (d.id IS NOT NULL OR c.document_id IS NOT NULL)
               AND (d.id IS NULL OR c.document_id IS NULL OR d.operations = 0 OR c.amount IS DISTINCT FROM d.amount
                    OR c.undecided > 0 OR c.excluded > 0) AS mismatch
    FROM docs d FULL JOIN costs c ON d.month_start = c.month_start AND d.id = c.document_id
)
SELECT p.month_start, p.stage, p.configured, count(a.id) AS documents,
       coalesce(sum(a.document_amount), 0) AS document_total,
       coalesce(sum(a.missing_rows), 0) AS missing_rows, coalesce(sum(a.missing), 0) AS without_project,
       coalesce(sum(a.linked), 0) AS linked, coalesce(sum(a.unlinked), 0) AS unlinked,
       coalesce(sum(a.free_rows), 0) AS free_rows, coalesce(sum(a.late_rows), 0) AS late_rows, coalesce(sum(a.undecided), 0) AS undecided,
       coalesce(sum(a.excluded), 0) AS excluded,
       CASE WHEN bool_or(a.mismatch) OR count(a.id) > 1
              OR (p.stage = 'closed' AND (count(a.id) <> 1 OR p.expected IS DISTINCT FROM jsonb_agg(a.id) FILTER (WHERE a.id IS NOT NULL)))
              OR (p.stage IS DISTINCT FROM 'closed' AND (count(a.id) > 0 OR p.expected NOT IN ('[]'::jsonb, 'null'::jsonb)))
            THEN 'review' WHEN count(a.id) = 0 THEN 'no_documents' ELSE 'matched' END AS links
FROM periods p LEFT JOIN comparison a ON a.month_start = p.month_start
WHERE p.stage IS NOT NULL OR a.month_start IS NOT NULL
GROUP BY p.month_start, p.stage, p.configured, p.expected
ORDER BY p.month_start

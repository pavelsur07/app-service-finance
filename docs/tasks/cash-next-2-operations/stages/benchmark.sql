CREATE TEMP TABLE audit_log (LIKE public.audit_log INCLUDING INDEXES);
CREATE TEMP TABLE cash_transaction AS SELECT id,company_id,counterparty_id,amount,currency,direction,description,occurred_at FROM public.cash_transaction LIMIT 0;
INSERT INTO cash_transaction SELECT md5(i::text)::uuid,md5((CASE WHEN i%5=0 THEN 1 ELSE i%100 END)::text)::uuid,null, i%10000, 'RUB','OUTFLOW','Операция '||i, date '2026-01-01'+(i%365) FROM generate_series(1,100000) i;
CREATE UNIQUE INDEX ON cash_transaction(id);
INSERT INTO audit_log SELECT md5(i::text)::uuid,md5((CASE WHEN i%5=0 THEN 1 ELSE i%100 END)::text)::uuid,'App\Cash\Entity\Transaction\CashTransaction', md5((i%100000)::text)::uuid::text, 'UPDATE',null,CASE WHEN i%3=0 THEN NULL ELSE md5((i%29)::text)::uuid END,timestamp '2026-01-01'+interval '30 seconds'*i FROM generate_series(1,1000000) i;
VACUUM ANALYZE audit_log;
VACUUM ANALYZE cash_transaction;
EXPLAIN (ANALYZE, BUFFERS) SELECT a.id, t.occurred_at, t.amount,cp.name FROM (SELECT a.* FROM audit_log a WHERE a.company_id = md5('1')::uuid AND a.entity_class = 'App\Cash\Entity\Transaction\CashTransaction' AND a.created_at >= '2026-07-01' AND a.created_at < '2026-08-01' AND a.action = 'UPDATE' AND a.actor_user_id IS NULL ORDER BY a.created_at DESC,a.id DESC LIMIT 50) a
 LEFT JOIN cash_transaction t ON t.company_id=a.company_id AND t.id=CASE WHEN a.entity_id ~* '^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$' THEN a.entity_id::uuid END
 LEFT JOIN counterparty cp ON cp.company_id=a.company_id AND cp.id=t.counterparty_id
 ORDER BY a.created_at DESC,a.id DESC;
EXPLAIN (ANALYZE, BUFFERS) SELECT a.id, t.occurred_at, t.amount,cp.name FROM (SELECT a.* FROM audit_log a WHERE a.company_id = md5('1')::uuid AND a.entity_class = 'App\Cash\Entity\Transaction\CashTransaction' AND a.created_at >= '2026-07-01' AND a.created_at < '2026-08-01' AND a.action = 'UPDATE' AND a.actor_user_id IS NULL AND a.entity_id IN (SELECT t.id::text FROM cash_transaction t LEFT JOIN counterparty cp ON cp.company_id=t.company_id AND cp.id=t.counterparty_id WHERE t.company_id=md5('1')::uuid AND (strpos(lower(t.description),'1001')>0 OR strpos(lower(cp.name),'1001')>0 OR strpos(lower(cp.display_name),'1001')>0 OR t.amount=1001)) ORDER BY a.created_at DESC,a.id DESC LIMIT 50) a
 LEFT JOIN cash_transaction t ON t.company_id=a.company_id AND t.id=CASE WHEN a.entity_id ~* '^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$' THEN a.entity_id::uuid END
 LEFT JOIN counterparty cp ON cp.company_id=a.company_id AND cp.id=t.counterparty_id
 ORDER BY a.created_at DESC,a.id DESC;
EXPLAIN (ANALYZE, BUFFERS) SELECT a.id, t.occurred_at, t.amount,cp.name FROM (SELECT a.* FROM audit_log a WHERE a.company_id = md5('1')::uuid AND a.entity_class = 'App\Cash\Entity\Transaction\CashTransaction' AND a.entity_id IN (SELECT t.id::text FROM cash_transaction t LEFT JOIN counterparty cp ON cp.company_id=t.company_id AND cp.id=t.counterparty_id WHERE t.company_id=md5('1')::uuid AND (strpos(lower(t.description),'1001')>0 OR strpos(lower(cp.name),'1001')>0 OR strpos(lower(cp.display_name),'1001')>0 OR t.amount=1001)) ORDER BY a.created_at DESC,a.id DESC LIMIT 50) a
 LEFT JOIN cash_transaction t ON t.company_id=a.company_id AND t.id=CASE WHEN a.entity_id ~* '^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$' THEN a.entity_id::uuid END
 LEFT JOIN counterparty cp ON cp.company_id=a.company_id AND cp.id=t.counterparty_id
 ORDER BY a.created_at DESC,a.id DESC;
EXPLAIN (ANALYZE, BUFFERS) SELECT DISTINCT a.actor_user_id FROM audit_log a WHERE a.company_id = md5('1')::uuid AND a.entity_class = 'App\Cash\Entity\Transaction\CashTransaction' AND a.actor_user_id IS NOT NULL;
EXPLAIN (ANALYZE, BUFFERS) SELECT count(*) FROM audit_log a WHERE a.company_id = md5('1')::uuid AND a.entity_class = 'App\Cash\Entity\Transaction\CashTransaction';
EXPLAIN (ANALYZE, BUFFERS) SELECT count(*) FROM audit_log a WHERE a.company_id = md5('1')::uuid AND a.entity_class = 'App\Cash\Entity\Transaction\CashTransaction' AND a.entity_id IN (SELECT t.id::text FROM cash_transaction t LEFT JOIN counterparty cp ON cp.company_id=t.company_id AND cp.id=t.counterparty_id WHERE t.company_id=md5('1')::uuid AND (strpos(lower(t.description),'1001')>0 OR strpos(lower(cp.name),'1001')>0 OR strpos(lower(cp.display_name),'1001')>0 OR t.amount=1001));

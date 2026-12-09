## Current checkpoint

**Phase:** handoff
**Status:** done — ждёт «run the migration and deploy #N»
**Stage base commit:** 85636c100 (origin/master)

### Completed
- Phase 0: происхождение статьи уже пишется — этап «колонки происхождения» отменён.
- Stage 1–2: домен, миграции, экран, баннер; отчёт — `stages/stage-1.md`.
- Внутреннее ревью: 1 BLOCKER + 3 IMPORTANT исправлены. Codex: раунд 1 (2 BLOCKER, 3 IMPORTANT) и
  раунд 2 (5 IMPORTANT) исправлены с тестами.

### Release
- Миграции: `Version20261209120000` (3 новые таблицы, обратима), `Version20261209120100`
  (нетранзакционная, `CREATE INDEX CONCURRENTLY` на `cash_transaction`, обратима). Данные не переносятся.
- Релиз — `production_action=release` с `release_sha` после «run the migration and deploy #N».

### After deploy
- Открыть /finance/cash-transactions/review у компании с операциями: период, порог, очередь.
- `SELECT indisvalid FROM pg_index JOIN pg_class ON oid = indexrelid WHERE relname = 'idx_cash_transaction_company_created_at'` → true.

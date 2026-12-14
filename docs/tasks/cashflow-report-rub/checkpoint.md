## Current checkpoint

**Phase:** Stage 2 / Work item 2.1
**Status:** implementing
**Stage base commit:** <коммит Stage 1 — см. `git log`, записан в plan.md>

### Completed
- Phase 0: бриф и решения Владельца — `TASK.md`; план из трёх Stage — `plan.md`.
- Stage 1 (курсы ЦБ в базе и их загрузка) — DONE, отчёт `stages/stage-1.md`.

### Checks and baseline
- Baseline — первая строка `plan.md`.
- Stage 1: `tests/Unit/Cash tests/Integration/Cash SchemaInSyncWithMigrationsTest` — OK (1144 tests);
  PHPStan по `src/Cash` и тестам — No errors; CS — чисто; `supercronic -test` — valid;
  живой прогон против ЦБ — по 1714 записей на валюту.

### Review status
- internal: Stage 1 — iteration 1, open: none
- external: Stage 1 — round 1, result: fixed without re-run (IMPORTANT 2: одна исправлена, одна
  отклонена с причиной в `stages/stage-1.md`)

### Exact next action
- 2.1: `CashflowReportParams::$inRub`, параметр запроса `view` в `CashflowReportRequestMapper`.

### Files to inspect first on resume
- `docs/tasks/cashflow-report-rub/plan.md` — правила пересчёта 1–8
- `site/src/Report/Cashflow/CashflowReportBuilder.php` — точка входа Stage 2
- `site/src/Cash/Infrastructure/Query/CashReportQuery.php` — строки отчёта и остатки

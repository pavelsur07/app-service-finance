## Current checkpoint

**Phase:** Stage 3 / Work item 3.1
**Status:** implementing
**Stage base commit:** коммит Stage 2 (`git log --oneline -3`; записан в `plan.md`)

### Completed
- Phase 0: бриф и решения Владельца — `TASK.md`; план из трёх Stage — `plan.md`.
- Stage 1 (курсы ЦБ в базе и их загрузка) — DONE, `stages/stage-1.md`, коммит `fc3c10933`.
- Stage 2 (расчёт отчёта в рублях) — DONE, `stages/stage-2.md`.

### Checks and baseline
- Baseline — первая строка `plan.md`.
- Stage 2: `tests/Unit/Report tests/Integration/Cash tests/Functional/Finance` — OK (898 tests);
  PHPStan по `src/Report src/Cash` и тестам — No errors; CS — чисто.

### Review status
- internal: Stage 2 — iteration 1, open: none
- external: Stage 2 — round 1, result: fixed without re-run (IMPORTANT 1, исправлена)

### Exact next action
- Stage 3: шаблоны `templates/report/cashflow.html.twig`, `cashflow/_filters`, `_table`, `_macros`,
  новый `_balances`; контроллер передаёт `rubRequested`; функциональный тест
  `tests/Functional/Finance/CashflowReportRubViewTest.php`; twigcs + lint:twig; скриншоты обоих видов.

### Files to inspect first on resume
- `docs/tasks/cashflow-report-rub/plan.md` — Stage 3
- `site/templates/report/cashflow/_table.html.twig`, `_balances.html.twig`
- `site/tests/Functional/Finance/CashflowReportRubViewTest.php`

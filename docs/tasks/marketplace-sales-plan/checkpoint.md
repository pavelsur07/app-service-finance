## Current checkpoint

**Phase:** Stage 1 → внешнее ревью; Stage 2 — план
**Status:** reviewing
**Stage base commit:** `76ae6c11d`

### Completed
- Phase 0: `TASK.md`, `plan.md`, `stages/stage-0.md` (коммиты `15b32f6c1`, `76ae6c11d`).
- Stage 1: модуль `MarketplaceSalesPlan` — запись плана, заполнение месяца, импорт xlsx.

### Checks and baseline
- `php bin/phpunit --testsuite unit` — 5113 тестов, OK (30.11.2026, `76ae6c11d`).

### Delivery
- PR main (`feat/marketplace-sales-plan`): Stage 1, 2, 4, 5 и документы задачи; две миграции — один релиз.
- PR B (`feat/ozon-orders-facts` от `master`): Stage 3, без миграции Symfony.

### Exact next action
- Итог внешнего ревью Stage 1 → `stages/stage-1.md`; Stage 2 (вкладка «План»).

### Files to inspect first on resume
- `docs/tasks/marketplace-sales-plan/plan.md`, `stages/stage-1.md`.

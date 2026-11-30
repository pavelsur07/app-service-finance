## Current checkpoint

**Phase:** Stage 4 / Work item 4.2
**Status:** implementing
**Stage base commit:** `ef0ddc639`

### Completed
- Phase 0: `TASK.md`, `plan.md`, `stages/stage-0.md` (коммиты `15b32f6c1`, `76ae6c11d`).
- Stage 1: модуль `MarketplaceSalesPlan` — запись плана, заполнение месяца, импорт xlsx (`9a707c534`, `672cdd8ff`); внешнее ревью — fixed without re-run.
- Stage 2: экран «План-Факт» — вкладки «РнП» (заглушка) и «План», заполнение месяца, файл плана, меню.

### Checks and baseline
- `php bin/phpunit --testsuite unit` — 5113 тестов, OK (30.11.2026, `76ae6c11d`).

### Delivery
- PR main (`feat/marketplace-sales-plan`): Stage 1, 2, 4, 5 и документы задачи; две миграции — один релиз.
- PR B (`feat/ozon-orders-facts` от `master`): Stage 3, без миграции Symfony.

### Exact next action
- Stage 4: модуль `MarketplaceOrders` — переводчики, таблицы, команда, гейт, Facade.
- PR B (`feat/ozon-orders-facts`, `8e2bc015f`, worktree `/home/deploy/projects/asf-ozon-orders`): полные гейты и финальное ревью идут; дальше push, PR, merge+deploy, приёмка цены.

### Files to inspect first on resume
- `docs/tasks/marketplace-sales-plan/plan.md`, `stages/stage-1.md`.

## Current checkpoint

**Phase:** Handoff PR main
**Status:** implementing
**Stage base commit:** `b3b6d21bd`

### Completed
- Phase 0: `TASK.md`, `plan.md`, `stages/stage-0.md` (коммиты `15b32f6c1`, `76ae6c11d`).
- Stage 1: модуль `MarketplaceSalesPlan` — запись плана, заполнение месяца, импорт xlsx (`9a707c534`, `672cdd8ff`); внешнее ревью — fixed without re-run.
- Stage 2: экран «План-Факт» — вкладки «РнП» (заглушка) и «План», заполнение месяца, файл плана, меню (`ef0ddc639`).
- Stage 3: PR B `feat/ozon-orders-facts` (`8e2bc015f`, `8ccd6b8ae` — находки финального ревью).
- Stage 4: модуль `MarketplaceOrders` (`b3b6d21bd`, `e58ea32d4` — находки внешнего ревью).
- Stage 5: вкладка «РнП» (`2baea0642`).
- Handoff: внешнее ревью (`5a5d22378`, `6cafdaf6c`) и финальное ревью (`ee207ae8b`) — fixed without re-run; `handoff.md`.

### Checks and baseline
- `php bin/phpunit --testsuite unit` — 5113 тестов, OK (30.11.2026, `76ae6c11d`).

### Delivery
- PR main (`feat/marketplace-sales-plan`): Stage 1, 2, 4, 5 и документы задачи; две миграции — один релиз.
- PR B (`feat/ozon-orders-facts` от `master`): Stage 3, без миграции Symfony.

### Exact next action
- Полные гейты PR main (stan, unit, integration, functional) → push обеих веток, PR, Ready → вопрос Владельцу
  «run the migration and deploy» по PR B и PR main (обе с миграциями: goose `00011` и две Doctrine).
- После PR B в master: влить master в PR main, Changelog PR main → 2.269–2.272.

### Files to inspect first on resume
- `docs/tasks/marketplace-sales-plan/plan.md`, `stages/stage-1.md`.

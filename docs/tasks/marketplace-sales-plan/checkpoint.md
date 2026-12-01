## Current checkpoint

**Phase:** Stage 7 (по месяцу-основе в панели)
**Status:** implementing
**Stage base commit:** `bcfe9101b`

### Completed
- Phase 0: `TASK.md`, `plan.md`, `stages/stage-0.md` (коммиты `15b32f6c1`, `76ae6c11d`).
- Stage 1: модуль `MarketplaceSalesPlan` — запись плана, заполнение месяца, импорт xlsx (`9a707c534`, `672cdd8ff`); внешнее ревью — fixed without re-run.
- Stage 2: экран «План-Факт» — вкладки «РнП» (заглушка) и «План», заполнение месяца, файл плана, меню (`ef0ddc639`).
- Stage 3: PR B `feat/ozon-orders-facts` (`8e2bc015f`, `8ccd6b8ae` — находки финального ревью).
- Stage 4: модуль `MarketplaceOrders` (`b3b6d21bd`, `e58ea32d4` — находки внешнего ревью).
- Stage 5: вкладка «РнП» (`2baea0642`).
- Handoff: внешнее ревью (`5a5d22378`, `6cafdaf6c`) и финальное ревью (`ee207ae8b`) — fixed without re-run; `handoff.md`.
- Релиз 30.11: #3180, #3181 (обе миграции), #3182 (живая форма фактов Ozon); приёмка — `handoff.md`.
- Stage 6: шапки и панель дней — #3183 на проде 30.11.

### Checks and baseline
- `php bin/phpunit --testsuite unit` — 5113 тестов, OK (30.11.2026, `76ae6c11d`).

### Delivery
- PR main (`feat/marketplace-sales-plan`): Stage 1, 2, 4, 5 и документы задачи; две миграции — один релиз.
- PR B (`feat/ozon-orders-facts` от `master`): Stage 3, без миграции Symfony.

### Exact next action
- Stage 7 (`stages/stage-7.md`, ветка `feat/sales-plan-base-month`): PR, merge и деплой без миграций — по «делай» от 01.12.
- 01.12 после 09:44 — первый прогон `app:marketplace-orders:health-check` (GlitchTip / лог cron); ночью 01.12 таблица
  заказов сверена SQL: расхождений и висячих строк 0.

### Files to inspect first on resume
- `docs/tasks/marketplace-sales-plan/plan.md`, `stages/stage-1.md`.

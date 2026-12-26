# self-buyout-cost-return — handoff

**Branch:** `feat/self-buyout-cost-return` · **PR:** https://github.com/pavelsur07/app-service-finance/pull/3355

## Summary of stages
- Stage 1 — показатели, список с итогом периода, Excel, «Динамика», импорт без «Товар вернулся»
- Stage 2 — вкладка «Самовыкупы», «По SKU», Unit Extended

## Migrations
- нет

## Public API / contract changes
- `GET /api/marketplace-economics/self-buyouts`: `revenue`, `cost_price_unit`, `cost_price_return`, `cost_price_missing` в строке; `totals` за период
- `GET /api/marketplace-economics/sku`: `cost_price_sold`, `cost_price_returns`, `cost_price_self_buyout` и сортировки по ним
- предпросмотр импорта: поля `goods_returned` больше нет; в записи отметок оно необязательно (по умолчанию true)

## Checks
- `make site-accept` на a36dfd5b9 — style, strict-types, phpstan, unit, integration, functional: exit 0
- lint, typecheck, Vitest 573, build, сверка `schema.d.ts`, twigcs — OK
- Chromium 1440 и 390 px: вкладка «Самовыкупы» и форма, ответы API тестовые
- Unit Extended: отрисовка таблицы с самовыкупами и без — заголовки и ячейки совпадают; в браузере не открывалась, «По SKU» — тоже

## Reviews
- internal (отдельная сессия): BLOCKER 0, IMPORTANT 1, MINOR 7, FOLLOW-UP 3 — IMPORTANT и MINOR исправлены
- external (Codex, 1 раунд, только по диффу: песочница не дала читать репозиторий): BLOCKER 0, IMPORTANT 1 — предупреждение о пересчёте итога за весь период; исправлено с тестом, fixed without re-run

## Risks, limitations, follow-ups
- Unit Extended берёт себестоимость из продажи, а не цену на дату: если цену задали позже и продажи не пересчитаны, его возврат отличается от вкладки и «По SKU»
- FOLLOW-UP: товар, проданный в один день в двух кабинетах, учитывается по каждому кабинету (прежнее поведение)
- FOLLOW-UP: Unit Extended показывает 0, когда себестоимость не задана

## Post-deploy
- read-only: итог возврата за декабрь сверить с контрольной суммой, записанной до изменения

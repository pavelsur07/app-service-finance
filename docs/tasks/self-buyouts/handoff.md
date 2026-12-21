# self-buyouts — handoff

**Branch:** `feat/self-buyouts` · **PR:** https://github.com/pavelsur07/app-service-finance/pull/3292 · **CI:** запускается после Ready

## Summary of stages
- Stage 1 — данные и расчёт витрины: таблица `me_self_buyout` («N штук SKU в дату»), доля n = min(отмечено, продано) переносится в статью «Самовыкупы» на СМ2, себестоимость вернувшегося товара сторнируется, вознаграждение агента и НДС выручки самовыкупа — стоимость самовыкупа; ОПиУ без изменений; `RULES_VERSION = economics-8`.
- Stage 2 — API отметок (список, запись пакетом, удаление, поиск товара, предпросмотр импорта xlsx), CSRF и `MARKETPLACE_WRITE`; вид «Как в отчёте МП» (`self_buyouts=0`); колонки самовыкупов в R1, xlsx, письме R3 (порог доли 20 %).
- Stage 3 — вкладка «Самовыкупы» (React-остров), переключатель вида в R1 и «Динамике».
- Handoff — исправления финального внутреннего и внешнего ревью (`stages/handoff-review.md`).

## Files changed
- `site/src/MarketplaceEconomics/**` — расчёт, Store, Query, API, контроллеры, экспорт, DTO
- `site/migrations/Version20261221120000.php`
- `site/templates/marketplace_economics/*`, вкладки в `marketplace_pl_projection`, `marketplace_quality`, письмо `economics_weekly_report.txt.twig`
- `site/assets/react/modules/marketplace-economics/**`, entry `marketplace_economics_self_buyouts_page`, `vite.config.js`, `assets/api/schema.d.ts`
- тесты: `tests/{Unit,Integration,Functional}/MarketplaceEconomics`
- `ARCHITECTURE.md` (раздел MarketplaceEconomics), `docs/architecture/changelog.md` 2.378–2.381, `CLAUDE.frontend.md`

## Migrations
- `Version20261221120000` — новая таблица `me_self_buyout` (unique `(company_id, listing_id, buyout_date)`, индекс `(company_id, buyout_date)`, CHECK). Существующие данные не затрагиваются. Обратима: `down()` удаляет таблицу и отказывает, если в ней есть отметки. Release — по `docs/workflow/release.md` (backup → миграция → deploy).
- После деплоя смена `RULES_VERSION` на `economics-8` ставит все дни витрины в очередь пересчёта cron `staleDays` (порциями); дни с правкой отметок — первыми.

## Public API / contract changes
- новые: `GET/POST /api/marketplace-economics/self-buyouts`, `DELETE …/{id}`, `GET …/listings`, `POST …/import`
- `GET /api/marketplace-economics/sku` — параметр `self_buyouts`, поля `self_buyout_qty`, `self_buyout`, `self_buyout_per_unit`, `self_buyout_share`; сортировки по ним
- Facade модуля без изменений

## Checks
- `make site-accept` (HEAD 76bd9db53): style, strict-types, phpstan (весь проект), unit — OK; integration — 3545 тестов, 282 errors / 7 failures — **pre-existing, окружение**: `site/var/storage` принадлежит root, контейнер не пишет. Набор упавших тестов совпадает 1:1 (289 = 289) с прогоном 2026-12-20 до ветки (`var/accept/20261220T112432Z-…`).
- functional отдельно (acceptance остановился на integration): 1920 тестов, 15 errors / 27 failures — все в Cash, OneC, MarketplaceAds, Catalog, Telegram, импорте Inventory (модули ветка не трогает), все — запись файлов в `var/storage` (загрузки, объектное хранилище).
- `tests/{Unit,Integration,Functional}/MarketplaceEconomics` — OK (83 tests, 788 assertions)
- `make site-cs-twig` — OK (431 файл)
- frontend: `npm run lint` — 0; `npm run test:unit` — 391 OK; `npm run build` — OK; `openapi-typescript` diff со `schema.d.ts` — совпадает
- регрессионные тесты находок ревью — красные на старом коде, зелёные на новом (гонка первого пересчёта, порог письма, `items:[null]`)

## Reviews
- internal: по итерации на Stage; финальное — свежая сессия: BLOCKER 0, IMPORTANT 1, MINOR 8, FOLLOW-UP 3; всё исправлено, кроме MINOR-5 (follow-up)
- external: Stage 1 — 1 раунд (fixed without re-run); handoff — 1 раунд Codex: BLOCKER 0, IMPORTANT 2, MINOR 1 — исправлены, fixed without re-run. Ограничение: Codex не мог выполнять команды (`bwrap` в его песочнице) — ревью по диффу и контексту.
- отклонённых находок нет

## Risks, limitations, follow-ups
- после деплоя пересчёт всей истории витрины по `economics-8` — нагрузка на cron; данные «Экономики» до пересчёта дня — по прежним правилам
- ручной smoke в браузере не выполнен (локально нет веб-сервера); разметка и props покрыты функциональными тестами
- импорт — только xlsx (CSV нет)
- FOLLOW-UP: SQL-поиск товара в фасаде Marketplace вместо фильтра в памяти; пулы, распределённые на SKU, не реклассифицируются; `pending` — по любому каналу компании за дату; смена даты или товара отметки — удалить и добавить
- FOLLOW-UP окружения: `site/var/storage` принадлежит root — гасит ~330 тестов в локальном acceptance

## Owner decision
Ready: PR #3292 "feat(marketplace-economics): самовыкупы в экономике SKU" — добавляет миграцию Version20261221120000: новая таблица me_self_buyout, существующие данные не затрагиваются; обратима (down отказывает, если отметки уже есть). Выполнить release с backup, миграцией и deploy?
Reply: "run the migration and deploy #3292"

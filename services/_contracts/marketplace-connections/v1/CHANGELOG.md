# marketplace-connections — CHANGELOG

## Правка (2026-12-19) — баланс WB

- Новое значение `resource_types` у `provider=wildberries`: `wb.finance.balance` (`/api/v1/account/balance`),
  тем же компаниям, что остальные финансовые ресурсы WB. Схема не менялась.

## Правка (2026-12-19) — баланс Ozon

- Новое значение `resource_types` у seller: `ozon.finance.balance` (`/v1/finance/balance`), всем кабинетам
  с ключом seller, как остальные финансовые ресурсы. Схема не менялась.

## Правка (2026-12-08) — отчёты по заказам рекламы Ozon

- Новое значение `resource_types`: `ozon.ads.statistics.orders` — тем же компаниям, что
  `ozon.ads.statistics` (`ozon_fetcher.ads_reports_companies`). Схема не менялась.

## Правка (2026-11-18) — поиск по карточкам WB

- Новое значение `resource_types` у Wildberries: `wb.analytics.search` (API аналитики тем же
  токеном, у WB — только с подпиской «Джем»), тем же компаниям, что отчёт. Схема не менялась.

## Правка (2026-11-18) — воронка продаж WB

- Новое значение `resource_types` у Wildberries: `wb.analytics.funnel` (API аналитики тем же
  токеном), тем же компаниям, что отчёт (`wb_fetcher.finance_companies`). Схема не менялась.

## Правка (2026-11-18) — воронка продаж Ozon

- Новое значение `resource_types` у seller: `ozon.analytics.funnel` (`/v1/analytics/data`), тем же
  компаниям, что поисковая аналитика (`ozon_fetcher.search_analytics_companies`), без условия
  `ozon.stocks`. Схема не менялась.

## Правка (2026-11-15) — реклама WB

- Новое значение `resource_types` у Wildberries: `wb.ads.daily` (API продвижения тем же токеном),
  тем же компаниям, что отчёт (`wb_fetcher.finance_companies`). Схема не менялась.

## Правка (2026-11-02) — Wildberries

- Endpoint отвечает на `provider=wildberries` (раньше 422): кабинет — seller-подключение WB,
  `seller.client_id` — id подключения (единица лимита WB), `performance: null`.
- Новые значения `resource_types`: `wb.finance.sales-report.daily`, `wb.finance.sales-report.weekly`
  (детальный отчёт о реализации); выдаются по списку `wb_fetcher.finance_companies`. Схема не менялась.

## Правка (2026-10-24) — акции, поставки, кластеры

- Новые значения `resource_types` у seller: `ozon.actions`, `ozon.supplies`, `ozon.clusters`
  (снимки 05:00). Выдаются по списку `ozon_fetcher.reference_companies`. Схема не менялась.

## Правка (2026-10-24) — возвраты

- Новое значение `resource_types` у seller: `ozon.returns` (`/v1/returns/list`). Выдаётся по списку
  `ozon_fetcher.returns_companies`. Схема не менялась.

## Правка (2026-10-24) — поисковая аналитика

- Новые значения `resource_types` у seller: `ozon.analytics.queries` и
  `ozon.analytics.queries.details` (`/v1/analytics/product-queries[/details]`, Premium), только
  вместе с `ozon.stocks`. Выдаются по списку `ozon_fetcher.search_analytics_companies`. Схема не менялась.

## Правка (2026-10-24) — снимки цен и остатков по складам

- Новые значения `resource_types` у seller: `ozon.prices` (`/v5/product/info/prices`) и
  `ozon.stocks.warehouses` (`/v1/analytics/stocks`, только вместе с `ozon.stocks`), снимки 05:00.
  Выдаются по списку `ozon_fetcher.snapshots_companies`. Схема не менялась.

## Правка (2026-10-22) — остатки: без снимка конца недели

- `ozon.stocks.week-close` снят до первой выдачи задач (воскресенье 26.10): решение Владельца —
  «неделя готова» в понедельник 06:00, конец недели — ежедневный снимок понедельника `ozon.stocks`.
  Схема не менялась.

## Правка (2026-10-22) — реклама: отчёты по товарам

- `ozon.ads.statistics` больше не выдаётся всем кабинетам с performance: вместе с новым
  `ozon.ads.statistics.tail` — только компаниям `ozon_fetcher.ads_reports_companies` из тех,
  кому выданы ресурсы рекламы (`ozon_fetcher.ads_companies`). До этого сервис ресурс не грузил.
  Кабинет только с performance без списков получает пустой `resource_types`. Схема не менялась.

## Правка (2026-10-22) — реклама: кампании, расход, дневная статистика

- Новые значения `resource_types` у performance: `ozon.ads.campaigns`, `ozon.ads.expense`,
  `ozon.ads.daily`. Выдаются по списку `ozon_fetcher.ads_companies`. Сервис начинает
  держать `credentials.performance.client_secret` в памяти (токен Performance). Схема не менялась.

## Правка (2026-10-22) — остатки

- Новые значения `resource_types` у seller: `ozon.stocks` (снимок 05:00) и
  `ozon.stocks.week-close` (отсечка недели, воскресенье 23:30), оба — `/v4/product/info/stocks`.
  Выдаются по списку `ozon_fetcher.stocks_companies`. Схема не менялась.

## Правка (2026-10-21) — каталог товаров

- Новые значения `resource_types` у seller: `ozon.products.list`, `ozon.products.info`
  (`/v3/product/list`, `/v3/product/info/list`). Выдаются по списку
  `ozon_fetcher.products_companies`. Схема не менялась.

## Правка (2026-10-21) — начисления по отправлениям

- Новое значение `resource_types` у seller: `ozon.finance.accrual-postings`
  (`/v1/finance/accrual/postings`). Выдаётся только кабинетам с ресурсами
  отправлений и по списку `ozon_fetcher.accrual_postings_companies`. Схема не менялась.

## Правка (2026-10-21) — ресурсы отправлений

- Новые значения `resource_types` у seller: `ozon.orders.fbo`, `ozon.orders.fbs`
  (`/v3/posting/fbo/list`, `/v4/posting/fbs/list`). Выдаются не всем кабинетам с
  seller, а по списку компаний в Symfony (`ozon_fetcher.orders_companies`) —
  поле по-прежнему выводимое, сервис грузит только объявленные ресурсы.
  Схема не менялась (аддитивно).

## Правка проекта (2026-10-17, до утверждения)

- Пример `resource_types` — `ozon.finance.accrual-by-day` вместо
  `ozon.finance.transaction-list`: Ozon снял `/v3/finance/transaction/list`
  09.09.2026. Перечислены значения seller первой волны. Структура схемы не
  менялась.

## v1.0.0-draft (2026-10-13) — первый проект

Решения:

- credentials сгруппированы по типу ключа (`seller` / `performance`), не по
  ресурсу: у кабинета может быть любое подмножество типов, включая пустое.
- `resource_types` — выводимое поле (из наличия ключей), не источник истины.
- Ответ — полный снапшот активных подключений, не дельты: проще кэш и
  восстановление после сбоев.

Статус: **проект** — согласовать с реализацией в Symfony
(`MarketplaceConnection`, `Active*ConnectionsQuery`, `ConnectionApiKeyCodec`)
до утверждения; после утверждения изменения только через v2.

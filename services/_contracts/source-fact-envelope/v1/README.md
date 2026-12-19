# source-fact-envelope v1

Канал «сервис загрузки → Symfony» для данных, которые сервис загружает
периодами (начисления дня, отчёт недели). Schema: [schema.json](schema.json),
примеры — [examples/](examples/), история решений — [CHANGELOG.md](CHANGELOG.md).
Статус: **действует** с 2026-11-13, ресурсы `ozon.finance.accrual-by-day`, `ozon.ads.statistics` (с 2026-11-14), `ozon.ads.statistics.orders` (с 2026-12-08), `ozon.ads.expense` и `ozon.ads.campaigns` (с 2026-12-09), `wb.finance.sales-report.daily` (с 2026-11-14), `ozon.analytics.funnel` и `wb.analytics.funnel` (с 2026-11-18), `wb.analytics.search` (с 2026-11-19), `ozon.finance.accrual-types` (с 2026-11-29), `ozon.orders.fbo` и `ozon.orders.fbs` (с 2026-11-30), `ozon.finance.balance` и `wb.finance.balance` (с 2026-12-19).

Снимки «на сейчас» (остатки, поставки) идут другим контрактом —
`service-snapshot` v1 (pull без подтверждения).

## Что такое факт

**Факт — одна запись источника целиком**, как её вернул API провайдера:
`payload` — исходный JSON записи без изменений. Сервис не раскладывает запись
на суммы, не назначает категорию, признание, период и SKU
(`services/AGENTS.md` §1) — разбор делает Symfony в переводчике канала.

Сервис добавляет к записи только:

- `source_key` — стабильный ключ записи внутри ресурса (семантика — ниже);
- `payload_hash` — идентификатор версии записи: SHA-256 байтов записи в ответе
  источника. Symfony его не пересчитывает (JSON в пути перекодируется) и
  использует только для сравнения версий.

Запись идентична прежней, если совпадают `source_key` и `payload_hash`.
Одинаковые записи внутри одной пачки — одна запись.

## Пачка

**Пачка — одна загруженная ревизия одного периода одного кабинета**:
`(connection_ref, resource_type, period_key, revision)`. Источник изменил
период (дописал, исправил, убрал запись) — сервис при следующей загрузке
получает другой `content_hash`, ревизия растёт, появляется новая пачка с
**полным** содержимым периода. Перезагрузка без изменений пачку не создаёт.

Правила приёма на стороне Symfony:

- ревизия применяется целиком: записи, которых нет в новой ревизии периода,
  перестают быть действующими; прежние версии не затираются;
- ревизия не новее уже применённой — подтверждается без применения;
- `batch_id` стабилен для ревизии — повторное получение безопасно.

## Доставка: pull и подтверждение

Все вызовы — `Authorization: Bearer <SERVICE_API_TOKEN>` (токен направления
«Symfony → сервис», `services/AGENTS.md` §3), только внутри docker-сети.

| Вызов | Что делает |
|---|---|
| `GET /internal/source-facts?resource_type=…&after=…&limit=…` | Неподтверждённые пачки ресурса по порядку постановки, только метаданные. `limit` 1–500, по умолчанию 100. `next_cursor` — для следующей страницы, `null` — пачек больше нет. Курсор непрозрачен. |
| `GET /internal/source-facts/page?batch_id=…&page=N` | Записи страницы `N` (с 1) пачки. Доступна и после подтверждения. |
| `POST /internal/source-facts/ack` `{"batch_ids": [...]}` | Пачки больше не выдаются списком. До 1000 идентификаторов; повтор и неизвестные идентификаторы — не ошибка. |

Symfony подтверждает пачку **после** commit применения. Пачка, которую нельзя
принять (неизвестная `schema_version`, неизвестный кабинет, ответ вне схемы,
расхождение `record_count`), **не подтверждается**: она остаётся в
списке, уходит в карантин Symfony и поднимает гейт — не пропускается молча.

## Ошибки

Формат — `{"error": {"code", "message"}}`.

| Статус | `code` | Когда | Повтор |
|---|---|---|---|
| 401 | `internal_auth_required` | нет или неверный токен | нет — дефект настройки |
| 422 | `invalid_request` | ресурс не публикуется, чужой курсор, `limit`/`page`/`batch_ids` вне границ | нет — дефект клиента |
| 404 | `batch_not_found` | нет пачки или страницы | нет |
| 502 | `fact_page_invalid` | страница ревизии потеряна, повреждена или не режется на записи | нет — нарушен инвариант хранения |
| 503 | `facts_unavailable`, `ingestion_disabled` | БД или S3 сервиса недоступны; загрузка выключена | да |

## `source_key`

Семантика за провайдером, версионируется вместе с контрактом.

| resource_type | `source_key` | `period_key` |
|---|---|---|
| `ozon.finance.accrual-by-day` | `ozon:accrual-by-day:{accrual_id}`; у записи без пригодного `accrual_id` (`^[A-Za-z0-9_.-]{1,128}$`) — `ozon:accrual-by-day:fallback-{sha256(payload)[:16]}` | `YYYY-MM-DD`, день начисления |
| `ozon.finance.accrual-types` | `ozon:accrual-types:{id}`. ID — положительное целое в канонической десятичной форме. `payload` — объект из `accrual_types` ответа `/v1/finance/accrual/types` целиком, включая `name` и `description`, если они присутствуют. Пустой справочник, непригодный ID и разные записи с одинаковым ID считаются ошибкой страницы | `ref`, справочник кабинета |
| `ozon.ads.statistics` | `ozon:ads-statistics:{campaign_id}:{sku}`; повтор пары в отчёте дня — `…:{n}` по порядку строк; небезопасная часть (`^[A-Za-z0-9_.-]{1,64}$`) — `x{sha256(payload)[:16]}`. `payload` — строка CSV отчёта Performance: колонки по заголовку, значения строками как в CSV (`"1152,19"`), плюс `campaign_id` и `sku` | `YYYY-MM-DD`, день статистики |
| `ozon.ads.statistics.orders` | `ozon:ads-orders:{report}:{ID заказа}:{sku}`, `report` — `search-promo` или `all-sku-promo` (по колонке «Источник заказов»); повтор и небезопасная часть — как у `ozon.ads.statistics`. `payload` — строка CSV отчёта Performance по заказам «Оплаты за заказ»: колонки по заголовку, значения строками, плюс `sku` — заказанный SKU. Ревизия дня — оба отчёта; кампаний нет — 0 записей | `YYYY-MM-DD`, день списания (МСК) |
| `ozon.ads.expense` | `ozon:ads-expense:{id}`, `id` — кампания; повтор и небезопасная часть — как у `ozon.ads.statistics`. `payload` — строка `rows` ответа `/api/client/statistics/expense/json` как есть (`id`, `title`, `date`, `moneySpent`, `bonusSpent`, `prepaymentSpent` — строками); дня без расхода — 0 записей | `YYYY-MM-DD`, день расхода (МСК) |
| `ozon.ads.campaigns` | `ozon:ads-campaigns:{id}`. `payload` — `{"id","advObjectType","state"}` кампании из `list` как в ответе; архивные не передаются | `YYYY-MM-DD`, день снимка (МСК) |
| `wb.finance.sales-report.daily` | `wb:sales-report.daily:{rrdId}`; строка без числового `rrdId` — `wb:sales-report.daily:fallback-{sha256(payload)[:16]}`. `payload` — строка ответа finance-api `sales-reports/detailed` как есть (camelCase-поля); пустая последняя страница `[]` — 0 записей | `YYYY-MM-DD`, день отчёта (МСК) |
| `wb.ads.daily` | `wb:ads.daily:{advertId}`. `payload` — кампания дня: `{"advertId": "…", "expenses": [строки /adv/v1/upd кампании как есть], "statistics": строка /adv/v3/fullstats кампании как есть или null}`; день без списаний — 0 записей | `YYYY-MM-DD`, день списания (МСК) |
| `ozon.analytics.funnel` | `ozon:analytics.funnel:{sku}`. `payload` — строка SKU ответа `/v1/analytics/data` как есть: `{"dimensions": [{"id", "name"}], "metrics": [14 чисел]}`, метрики по порядку запроса сервиса (`ozon.FunnelMetrics`, порядок — часть контракта). День, который Ozon не отдал по тарифу кабинета, — одна запись `ozon:analytics.funnel:unavailable` с `payload` `{"subscription_required": true}` | `YYYY-MM-DD`, день МСК |
| `wb.analytics.funnel` | `wb:analytics.funnel:{nmId}`. `payload` — `{"product": {"nmId"}, "statistic": {"selected": …как в ответе `sales-funnel/products`}}`; остальные поля карточки (остатки, рейтинг, прошлый период) не передаются | `YYYY-MM-DD`, день МСК |
| `wb.analytics.search` | `wb:analytics.search:{nmId}`. `payload` — `{"nmId", "openCard", "addToCart", "orders", "visibility", "avgPosition"}`: значения дня (`current` ответа `search-report/table/details`), показателя нет — `null`. День без подписки «Джем» — одна запись `wb:analytics.search:unavailable`, `payload` — `{"unavailable": true, "status": 402 \| 403}` | `YYYY-MM-DD`, день МСК |
| `ozon.orders.fbo`, `ozon.orders.fbs` | `ozon:orders:{posting_number}`; номер — `^[A-Za-z0-9_.-]{1,64}$`, иначе ошибка страницы. `payload` — `{"posting_number", "status", "created_at", "products": [{"sku", "offer_id", "quantity", "price", "currency_code"}]}`: поля отправления из `/v3/posting/fbo/list` и `/v4/posting/fbs/list` как есть, типы не меняются, отсутствующее поле — `null`: `price` — объект `{"amount": "<строка>", "currency": "RUB"}`, `currency_code` — `null`; у `ozon.orders.fbs` `created_at` — `null` (FBS v4 его не отдаёт, день заказа — день периода); повтор номера на странице — ошибка страницы. Остальные поля отправления (`substatus`, `analytics_data`, `financial_data`, данные покупателя) не передаются. Отправление на границе суток может прийти в двух соседних днях — потребитель относит его к дню своего `created_at` (у FBS — к дню периода); статус отправления старше 30 дней сервис не перечитывает | `YYYY-MM-DD`, день создания отправления (МСК) |
| `ozon.finance.balance` | `ozon:finance-balance` — одна запись на день. `payload` — ответ `/v1/finance/balance` за окно `date_from = date_to = день` целиком (`total`: `opening_balance`, `accrued`, `closing_balance`, `payments[]` — `{"currency_code","value"}`, суммы числами как у Ozon; `cashflows`); нет объекта `total` — ошибка страницы | `YYYY-MM-DD`, день МСК |
| `wb.finance.balance` | `wb:finance-balance` — одна запись на день снимка. `payload` — `{"schema": "wb-balance-v1", "fetched_at": RFC3339 UTC момента запроса, "balance": ответ `/api/v1/account/balance` как есть}` (`currency`, `current` — баланс, `for_withdraw` — доступно к выводу). Истории у WB нет: снимок берётся только в свой день | `YYYY-MM-DD`, день снимка МСК |

Ключи остальных ресурсов фиксируются здесь до реализации их публикации.

## Деньги

Сервис суммы не читает и не пересчитывает: они остаются внутри `payload` в
том виде, в котором их отдал источник. В БД сервиса данных источника нет —
пачка хранит только указатель на страницы ревизии в S3 (`services/AGENTS.md` §9).

## Неизвестное на приёме

Неизвестная `schema_version` → карантин в Symfony, не skip. Неизвестный тип
операции или категория внутри `payload` — карантин переводчика канала.

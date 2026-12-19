# Ozon Seller API — ресурсы и лимиты

Сверка этапа 0 (`docs/tasks/ozon-fetcher-ingestion/`), 2026-10-17. Источники:
рабочий PHP-код Symfony (прод), git-история удалённых клиентов, прод-отчёт
`app:marketplace:perf-report`, документация и публикации Ozon. Значения без
подтверждения на проде помечены **не подтверждено**.

Общее для всех методов: `POST https://api-seller.ozon.ru<endpoint>`, заголовки
`Client-Id`, `Api-Key`, `Content-Type: application/json`. Ответ ошибки —
конверт `{"code": <int>, "message": "..."}`.

## Ресурсы

### `ozon.finance.accrual-by-day` — `POST /v1/finance/accrual/by-day`

- **Запрос:** `{"date": "YYYY-MM-DD"}`; со второй страницы + `"last_id": "<курсор>"`.
  Ровно один день.
- **Ответ:** `{"accruals": [...], "last_id": "..."}`. Пустой `last_id` — конец.
  Отсутствующий или не-массивный `accruals` — **ошибка формы**, не пустой день.
- **Пагинация:** курсорная. Повтор курсора — ошибка. На проде день укладывается в
  одну страницу (выгрузка июня 2026); защитный предел — 100 страниц.
- **Структура:** `accrued_category` ∈ `POSTING | ITEM | NON_ITEM`; `accrual_id`
  — идентификатор начисления.
- **Задержка данных:** операции появляются до ~3 дней после события; Ozon
  дописывает начисления задним числом (`ozon_cpc`, переоформления «сторно +
  новое начисление», 01.10.2026).
- **Источник:** `site/src/Marketplace/Ozon/Infrastructure/Api/OzonAccrualByDayClient.php`.

### `ozon.finance.accrual-types` — `POST /v1/finance/accrual/types`

- **Запрос:** `{}`.
- **Ответ:** `{"accrual_types": [{"id": <int|string>, "name": "<код>", "description": "<описание>"}]}`.
  `name` — код услуги Ozon, `description` — название для продавца, если оно передано.
- **Пагинация:** одна страница. Ежедневная загрузка обновляет снимок `ref`.
  SourceFacts получает элементы массива целиком с ключами `ozon:accrual-types:{id}`.
- **Источник:** тот же клиент, `fetchServiceTypes`.

### `ozon.finance.realization` — `POST /v1/report/finance/realization/number/create`

1. `POST /v1/report/finance/realization/list` `{"from": "2026-11-01", "to": "2026-11-30"}`
   → `{"reports": [{"number", "from": "2026-11-1", "to": "2026-11-30"}]}` (день без ведущего нуля).
2. `POST /v1/report/finance/realization/number/create` `{"number"}` → `{"code"}`.
3. `POST /v1/report/info` `{"code"}` → `result.status`, `result.file` → CSV без авторизации.

- **Raw** — CSV: UTF-8, запятая, колонки `item_*`, `delivery_commission_*`, `return_commission_*`.
  До 08.12.2026 raw этого ресурса — JSON прежнего метода.
- **Не готов:** пустой `reports`, 404 или файл без строк. Не один отчёт за полный
  месяц — `invalid_response`: как складывать части, Ozon не описал.
- **Прежний `/v2/finance/realization`** отключается 17.01.2027; за ноябрь 2026 отдавал
  200 и пустой `rows` при готовом отчёте (замер 08.12.2026). Октябрь в JSON и CSV
  совпал: 372 строки, количества и суммы.
- **Symfony:** та же цепочка — `site/src/Marketplace/Ozon/Infrastructure/Api/OzonRealizationFetcher.php`.

### `ozon.finance.mutual-settlement` — `POST /v1/finance/mutual-settlement`

**Асинхронный отчёт** — другая механика, чем у остальных ресурсов:

1. `POST /v1/finance/mutual-settlement` `{"date": "YYYY-MM", "language": "DEFAULT"}`
   → `code` отчёта (`result.code`).
2. `POST /v1/report/info` `{"code": "<code>"}` → `result.status`
   (`success` → `result.file` — ссылка на файл; `failed` → ошибка; иначе — ждать).
3. `GET <file>` без заголовков авторизации (pre-signed) → файл (XLSX).

Raw этого ресурса — байты файла отчёта, не JSON.

**Не готов:** документа за месяц ещё нет — 404 `code 5`, `finance document not found`
(замер 08.12.2026 за ноябрь) → `not_ready`, повтор раз в сутки.

### `ozon.finance.balance` — `POST /v1/finance/balance`

«Финансы → Баланс» за день МСК (`docs/tasks/ozon-finance-balance/plan.md`).

- **Запрос:** `{"date_from": "YYYY-MM-DD", "date_to": "YYYY-MM-DD"}` — оба равны дню задачи (окно Ozon — до 30 дней).
- **Ответ** (спецификация Seller API, живой замер — после первого деплоя): `total` — `opening_balance`,
  `accrued`, `closing_balance` (`{"currency_code","value"}`), `payments[]` — выплаты периода **без дат**;
  `cashflows` — продажи, возвраты, услуги. Дата выплаты — день окна, где `payments` не пуст.
- **Проверка:** нет объекта `total.closing_balance` — `invalid_response`.
- **План:** догон с 2026-10-01 до вчера, вчера и 6 дней до него перечитываются раз в сутки; сегодня не грузится.
- **Факты:** одна запись на день, ключ `ozon:finance-balance`, payload — ответ целиком.
- Прежний `/v1/finance/cash-flow-statement/list` (периоды 1–15/16–конец) Ozon отключает 03.02.2027 — не используется.

### `ozon.orders.fbo`, `ozon.orders.fbs` — `POST /v3/posting/fbo/list`, `POST /v4/posting/fbs/list`

Замена снятых `/v2/posting/fbo/list` (400 с 19.10.2026) и `/v3/posting/fbs/list`
(400 с 21.10.2026) — `docs/tasks/ozon-orders-posting-list/problem.md`.

- **Запрос:** `{"filter": {"since": "<RFC3339 UTC>", "to": "<RFC3339 UTC>"}, "limit": 100,
  "sort_dir": "ASC", "with": {"analytics_data": true, "financial_data": true}}`; со второй
  страницы + `"cursor": "<курсор>"`. Окно — день МСК `[00:00; 00:00 следующего дня)`.
  `offset` и `dir` **не отправляются**: новые методы их молча игнорируют.
- **Ответ** (живой, 21.10.2026): `{"postings": [...], "has_next": <bool>, "cursor": "<40 символов>"}`
  на верхнем уровне, без `result`. У последней страницы `has_next: false`, `cursor: ""`.
  Отправление: `posting_number`, `order_id`, `order_number`, `status`, `substatus`,
  `created_at`, `in_process_at`, `products`, `analytics_data`, `financial_data`,
  `cancellation`, `legal_info` (у FBO — `null`), `additional_data` и др.
- **Пагинация:** курсорная, `limit` ≤ 100 (`limit: 101` → 400 `value must be inside range (0, 100]`).
  `has_next: true` без курсора, повтор курсора, полная страница без `has_next` и `cursor`,
  больше 1 000 страниц за окно (по номеру страницы окна, не попытки) — `invalid_response`
  (не обрезка окна). 400 на продолжении сохранённого курсора (после паузы или рестарта) —
  повтор окна с первой страницы (`stale_cursor`): срок жизни курсора Ozon не проверен.
- **Граница окна:** включает ли Ozon `to` — не проверено; отправление ровно в полночь может
  попасть в два дня — потребитель различает отправления по `posting_number`.
- **Смены статусов:** `filter.last_changed_status_date` без `since/to` — 400
  (`date since or date to must not be empty`; FBS — `filter.since and filter.to or
  filter.order_numbers must not be empty`); вместе с `since/to` FBO v3 его **молча
  игнорирует** (за 30 дней 2 348 отправлений с фильтром и без, те же статусы). Статус
  приходит в каждом отправлении — смены видны перечитыванием окон: сегодня — каждый проход
  планировщика, предыдущие 30 дней — раз в сутки (`ORDERS_TAIL_DAYS`, минимум 1 — вчерашний день
  дочитывается всегда), изменение — новая ревизия. Статус отправления старше 30 дней (поздний
  возврат, отмена) в raw не обновляется.
- **Персональные данные:** `addressee`, `customer`, `legal_info` не запрашиваются.
- **Факты** (`source-fact-envelope` v1.7.1): запись = отправление, ключ `ozon:orders:{posting_number}`,
  `payload` — `posting_number`, `status`, `created_at` и `products[]` с `sku`, `offer_id`, `quantity`,
  `price` (живой ответ — объект `{"amount": "1990.0000", "currency": "RUB"}`; нет — `null`) и `currency_code`
  (`null`). FBS v4 `created_at` не отдаёт — в факте `null`. Повтор номера на странице — ошибка. Остальное не публикуется: `substatus`
  и `analytics_data` меняются без смены статуса и меняли бы хеш записи при каждом перечитывании дня.
- **Включение:** ресурсы выдаются кабинетам по списку компаний в Symfony
  (`ozon_fetcher.orders_companies`, `site/config/services.yaml`): `[]` — никому, `['*']` — всем.
  Задача кабинета, с которого ресурс снят, в Ozon не ходит (`resource_disabled`, повтор через час).
- **Приоритет:** сегодня и хвост — обычный (5), догон — низкий (1): заказы не опережают
  финансовые отчёты в общей очереди кабинета (одна задача кабинета одновременно).

### `ozon.finance.accrual-postings` — `POST /v1/finance/accrual/postings`

Начисления по каждому отправлению дня. Symfony этот метод регулярно не грузит (коннектор —
`LogicException`, только ручная проба) — это новые данные
(`docs/tasks/marketplace-data-ingestion/stages/ozon-3-accrual-postings.md`).

- **Запрос:** `{"posting_numbers": [...]}` — 1…200 номеров; 201 → 400 `value must contain between 1
  and 200 items, inclusive`. Даты нет, пагинации нет.
- **Ответ** (живой, 21.10.2026): `{"posting_accruals": [{"posting_number": "...", "accruals": [...]}]}` —
  элемент на **каждый** запрошенный номер, в том числе с пустым `accruals`. Начисление: `type_id`,
  `accrued` (объект), `accrual_date`, `sku`, `quantity`, `seller_price`; до 8 на отправление.
  Начисления появляются после доставки или отмены и копятся неделями.
- **Проверка:** ответ должен покрыть запрос — недостающий, лишний или повторный номер, нет
  `posting_accruals` или `accruals` — `invalid_response`.
- **Номера:** из текущей ревизии заказов `ozon.orders.fbo` / `ozon.orders.fbs` того же дня
  (`fetch_task.content_pages` → `raw_object` → S3, sha256 сверяется); FBO+FBS без дублей по
  возрастанию, порции по 200; курсор — `отпечаток списка:последний номер` сохранённой порции: если
  заказы дня перечитаны и список изменился, день начинается заново (`orders_revised`, повтор). Заказы
  дня не загружены или их ревизия начата до конца дня (первая страница записана раньше полуночи МСК
  следующего дня, `content_started_at`) —
  `not_ready` (повтор через час); ревизия заказов без списка страниц (загружена до миграции 00004) —
  заказы дня ставятся на перезагрузку. Отправлений нет — служебная страница
  `{"posting_accruals": []}` без запроса.
- **Ошибки чтения raw заказов:** временные сбои S3 — повтор (`store`); объект повреждён (sha256, gzip),
  пропал или страница ревизии без `raw_object` — `orders_raw_invalid`, `failed_permanent` + ERROR
  (суточное перечитывание повторит задачу после новой ревизии заказов).
- **`period_key`:** день МСК создания отправлений. Сегодня не ставится; дни с `ORDERS_FROM` — догон;
  перечитываются 45 дней (`ACCRUAL_POSTINGS_DAYS`): 14 последних (`ACCRUAL_POSTINGS_DAILY_DAYS`) — раз в
  сутки, старшие — раз в неделю (в дни с возрастом 21, 28, 35, 42), потому что квота метода общая; приоритет
  перечитывания — низкий (1): задача, получившая 429, уходит в конец очереди кабинета по `next_run_at`. Заказы перечитываются 30 дней: на днях
  31–45 начисления перечитываются по последнему списку номеров (новых отправлений у старого дня нет).
- **Включение:** Symfony `ozon_fetcher.accrual_postings_companies` (`['*']`) — только среди кабинетов с заказами.

### `ozon.products.list` — `POST /v3/product/list`

Список всех товаров кабинета — снимок дня. Symfony грузит то же в 03:40
(`RefreshOzonListingCatalogAction`); план —
`docs/tasks/marketplace-data-ingestion/stages/ozon-4-products.md`.

- **Запрос:** `{"filter": {"visibility": "ALL"}, "last_id": "<курсор>", "limit": 1000}`; `limit` в
  `(0, 1000]`, 1001 → 400 `code 3`.
- **Ответ** (живой, 21.10.2026): `{"result": {"items": [...], "total": N, "last_id": "...",
  "total_items": N}}`; товар — `product_id`, `offer_id`, `sku`, `archived`, `has_fbo_stocks`,
  `has_fbs_stocks`, `is_discounted`, `quants`.
- **Пагинация:** `last_id` (keyset, base64). Последняя полная страница отдаёт **непустой** `last_id`;
  конец — следующая страница `items: []`, `last_id: ""`. Сохраняются все страницы, включая концевую
  пустую; пустая страница завершает обход и при непустом `last_id`.
- **Проверка:** нет `result`, `items`, строки `last_id` или неотрицательного `total` —
  `invalid_response`; непустая страница с уже виденным `last_id` — `invalid_response`; больше 1000
  страниц — `invalid_response`. 400 при продолжении с курсором — `stale_cursor`, снимок заново.
- **`period_key`:** день МСК снимка. Задача ставится только на сегодня, без перечитывания; задача за
  прошедший день в Ozon не ходит — `snapshot_missed`, `failed_permanent`, WARNING (пропуск виден в
  покрытии).

### `ozon.products.info` — `POST /v3/product/info/list`

Подробности по каждому товару списка того же дня.

- **Запрос:** `{"product_id": [...]}` — 1…1000; 1001 → 400 `no more than 1000 item(s)`; пустой
  массив → 400 `use either offer_id or product_id or sku`.
- **Ответ** (живой, 21.10.2026): `{"items": [...]}` без `result`; товар — `id`, `offer_id`, `sku`,
  `sources`, `barcodes`, `name`, `description_category_id`, `type_id`, цены, `stocks`, `statuses`,
  `commissions` и др. (39 полей), ≈ 3 КБ на товар. **Неизвестные `product_id` Ozon молча
  пропускает.**
- **Проверка:** нет `items` — `invalid_response`; `id` не из запроса, повторный или без `id` —
  `invalid_response`; недостающие (удалённые между списком и подробностями) — WARNING с числом.
- **id:** из текущей ревизии `ozon.products.list` того же дня (`content_pages` → S3), без дублей по
  возрастанию, порции по 1000; курсор — `отпечаток списка:последний id`, список изменился —
  `catalog_revised`, заново. Число товаров списка ≠ `total` — WARNING. Список дня не загружен —
  `catalog_not_loaded`, `not_ready` через 10 мин. Пустой каталог — служебная страница
  `{"items": []}` без запроса. Повреждённый raw списка — `catalog_raw_invalid` + ERROR.
- **Включение:** Symfony `ozon_fetcher.products_companies` (оба ресурса, ключ seller); подробности
  ставятся только кабинету со списком.

### `ozon.stocks` — `POST /v4/product/info/stocks`

Снимок остатков всех товаров кабинета
(`docs/tasks/marketplace-data-ingestion/stages/ozon-5-stocks.md`).

- **Запрос:** `{"filter": {"visibility": "ALL"}, "limit": 1000}`, со второй страницы — `"cursor"`;
  `limit` в `(0, 1000]`, 1001 → 400 `code 3`.
- **Ответ** (живой, 22.10.2026): `{"items": [...], "total": N, "cursor": "...", "total_items": N}` —
  без `result`; товар — `product_id`, `offer_id`, `stocks[]` (`type` fbo/fbs/rfbs, `present`,
  `reserved`, `sku`, `shipment_type`, `warehouse_ids`). Разбивки по складам нет.
- **Пагинация:** `cursor` до пустой страницы — последняя полная страница отдаёт непустой курсор;
  каждая страница, включая концевую пустую, — в raw. Непустая страница без курсора, повтор курсора,
  нет `items` / `cursor` / `total`, товар без `stocks` — `invalid_response`; потолок 1000 страниц.
  Битый курсор → 400 `invalid last_id ...` → `stale_cursor`, снимок с первой страницы.
- **`period_key`:** день МСК снимка, окно с 05:00; раньше окна — `snapshot_early`, ожидание его
  начала; после полуночи — `snapshot_missed` (`failed_permanent`, WARNING), загрузка, пересекающая
  полночь, прерывается. Перечитывания нет. Конец недели — снимок понедельника («неделя готова» в
  понедельник 06:00, решение Владельца 22.10); отдельного снимка в воскресенье нет.
- **Журнал:** INFO «stocks snapshot read» — страниц, товаров, разных SKU, `total`; товаров ≠ `total`
  — WARNING.
- **Включение:** Symfony `ozon_fetcher.stocks_companies` (ключ seller).

### `ozon.prices` — `POST /v5/product/info/prices`

Снимок цен всех товаров кабинета
(`docs/tasks/marketplace-data-ingestion/stages/ozon-8-prices-warehouse-stocks.md`).

- **Запрос:** `{"filter": {"visibility": "ALL"}, "limit": 1000}`, со второй страницы — `"cursor"`;
  `limit` в `(0, 1000]`, 1001 → 400 `code 3`.
- **Ответ** (живой, 24.10.2026): `{"items": [...], "cursor": "...", "total": N, "total_items": N}` —
  без `result`; товар — `product_id`, `offer_id`, `price{price, old_price, marketing_seller_price,
  min_price, net_price, retail_price, vat, currency_code, auto_action_enabled, …}`,
  `commissions{sales_percent_fbo/fbs/…, fbo_*_amount, fbs_*_amount}`, `marketing_actions`,
  `price_indexes`, `acquiring`, `volume_weight`.
- **Пагинация:** как у `ozon.stocks` (общий обход): `cursor` до пустой страницы; непустая страница
  без курсора, повтор курсора, нет `items` / `cursor` / `total`, товар без `product_id` —
  `invalid_response`; потолок 1000 страниц; 400 на курсоре — `stale_cursor`.
- **`period_key`:** день МСК снимка, окно с 05:00 — как `ozon.stocks`.
- **Журнал:** INFO «prices snapshot read» — страниц, товаров, `total`; товаров ≠ `total` — WARNING.
- **Включение:** Symfony `ozon_fetcher.snapshots_companies` (ключ seller).

### `ozon.stocks.warehouses` — `POST /v1/analytics/stocks`

Остатки по складам и кластерам Ozon по SKU снимка `ozon.stocks` того же дня
(`docs/tasks/marketplace-data-ingestion/stages/ozon-8-prices-warehouse-stocks.md`).
`/v2/analytics/stock_on_warehouses` Ozon пометил устаревшим: в нём нет `warehouse_id`, кластера,
брака и транзита.

- **Запрос:** `{"skus": ["…", …]}` — от 1 до 100 SKU строками; 101 или `{}` → 400 `code 3`
  `value must contain between 1 and 100 items, inclusive`. Пагинации нет.
- **Ответ** (живой, 24.10.2026): `{"items": [...]}`; строка — SKU × склад: `sku`, `offer_id`, `name`,
  `warehouse_id`, `warehouse_name`, `cluster_id`, `cluster_name`, `macrolocal_cluster_id`,
  `placement_zone`, `available_stock_count`, `valid_stock_count`, `transit_stock_count`,
  `requested_stock_count`, `waiting_docs_stock_count`, `expiring_stock_count`,
  `stock_defect_stock_count`, `transit_defect_stock_count`, `excess_stock_count`,
  `other_stock_count`, `return_from_customer_stock_count`, `return_to_seller_stock_count`,
  `outbound_*`, `ads`, `ads_cluster`, `idc`, `idc_cluster`, `days_without_sales*`,
  `turnover_grade*`, `item_tags`. SKU без строк — товар нигде не лежит (60 SKU → 1350 строк по 49 SKU).
- **Порции:** SKU снимка `ozon.stocks` дня (`stocks[].sku`) без дублей по возрастанию, по 100;
  порция — страница raw; курсор — `отпечаток списка SKU:индекс следующей порции`, у последней —
  `отпечаток:end` (повтор после несостоявшейся записи итога сверяет отпечаток со снимком). Строка
  остатков снимка без `sku` — `stocks_raw_invalid`. Снимок остатков
  не загружен — `stocks_not_loaded` (`not_ready`, 10 мин); перечитан между попытками —
  `stocks_revised`, день заново; повреждён — `stocks_raw_invalid` (ERROR). Пустой снимок —
  служебная страница `{"items":[]}` без запроса.
- **Проверка:** нет `items`, строка без `sku`, SKU вне порции — `invalid_response`.
- **`period_key`:** день МСК снимка, окно с 05:00 (задача — минутой позже `ozon.stocks`).
- **Журнал:** INFO «warehouse stocks read» — SKU снимка, запрошено, SKU со строками, строк.
- **Форма ответа:** набор полей сверяется с живой формой 24.10 (37 полей строки); расхождение —
  один WARNING «ozon response shape changed» с именами полей, raw сохраняется. То же у `ozon.prices`.
- **Включение:** Symfony `ozon_fetcher.snapshots_companies` — только вместе с `ozon.stocks`.

### `ozon.analytics.queries`, `ozon.analytics.queries.details` — поисковая аналитика Premium

Сводка и топ поисковых запросов по SKU за день МСК
(`docs/tasks/marketplace-data-ingestion/stages/ozon-9-search-analytics.md`).

Общая воронка — отдельный ресурс `ozon.analytics.funnel` (ниже).

- **`POST /v1/analytics/product-queries`:** `{"date_from": "DT00:00:00+03:00", "date_to":
  "DT23:59:59+03:00", "skus": ["…"], "page": 0, "page_size": 1000}`; `skus` обязательны (1–1000).
  Ответ — `items[]` (`sku`, `name`, `offer_id`, `category`, `unique_search_users`, `position`,
  `unique_view_users` — строка, `view_conversion`, `gmv`, `currency`), `total`, `page_count`,
  `analytics_period`. Только SKU с данными.
- **`POST /v1/analytics/product-queries/details`:** то же + `"limit_by_sku": 15` (максимум),
  `page_size` ≤ 100; ответ — `queries[]` (`sku`, `query`, `query_index`, `position`,
  `unique_search_users`, `unique_view_users`, `view_conversion`, `order_count`, `gmv`, `currency`).
- **Данные дневные**: диапазон по UTC и по МСК за день дают одно и то же, час — пусто. **Задержка** —
  день доступен с D−2 (D−1 — 400 `There is no data for the specified period`). **Глубина** — около
  33 дней (24.10 — с 21.09).
- **SKU** — из снимка `ozon.stocks` дня исполнения (до 05:00 — вчерашнего), порции по 1000; страницы
  `page` с 0 до `page_count − 1`; курсор — `отпечаток:порция:страница:page_count`, последняя страница —
  `отпечаток:end`. Сдвиг `page_count` между страницами — `search_shifted` (день заново); повтор
  страницы порции (и после рестарта), пустая
  страница до конца, страница за `page_count`, SKU вне порции, чужой `analytics_period` —
  `invalid_response`.
- **«Нет данных»**: день старше D−30 — `history_unavailable` (`failed_permanent`, WARNING); младше —
  `search_not_ready` (`not_ready`, 6 ч). День младше D−2 — `data_early`, без запроса.
- **План:** догон с 21.09 (не глубже D−33) до D−2, приоритет догона; хвост D−3…D−7 раз в сутки.
- **Журнал:** INFO «search analytics read» — SKU, страниц, строк; строк ≠ `total` — WARNING; смена
  формы ответа — WARNING.
- **Включение:** Symfony `ozon_fetcher.search_analytics_companies` — только вместе с `ozon.stocks`.

### `ozon.analytics.funnel` — `POST /v1/analytics/data`

Воронка продаж по SKU за день МСК (`docs/tasks/marketplace-funnel/TASK.md`, этап 4).

- **Доступ по тарифу.** Живая проверка 24.10.2026 (кабинет с Premium): метрики показов, переходов и
  корзин — 400 `code 3` `deprecated metrics used`; работали только `ordered_units` и `revenue`. По
  сторонним источникам метрики открывает Premium Plus; официального подтверждения нет. Сервис этот
  ответ ошибкой не считает: день закрывается служебной страницей `{"subscription_required":true}`
  (INFO «funnel skipped»), перечитывание хвоста пробует снова раз в сутки и заменит её данными.
  Дни старше хвоста после появления тарифа сами не догружаются.
- **Прод 18.11.2026.** Отказа 400 не получил ни один из четырёх кабинетов: двум Ozon отдал все 14
  метрик, двум — строки с двумя метриками (`ordered_units`, `revenue`, в порядке запроса) без ошибки.
  Symfony (`OzonFunnelTranslator`) переводит такую строку в заказы и выручку, остальные ступени —
  «нет данных».
- **Запрос:** `{"date_from": "D", "date_to": "D", "metrics": [...], "dimension": ["sku"],
  "limit": 1000, "offset": N}`. Метрики (14 — предел Ozon): `hits_view_search`, `hits_view_pdp`,
  `hits_view`, `session_view_search`, `session_view_pdp`, `session_view`, `hits_tocart_search`,
  `hits_tocart_pdp`, `hits_tocart`, `ordered_units`, `revenue`, `returns`, `cancellations`,
  `delivered_units`. Конверсии считаются из них; `position_category` не грузится.
- **Ответ** (по документации Ozon, **живой формой не подтверждён**): `{"result": {"data":
  [{"dimensions": [{"id": "<sku>", "name"}], "metrics": [...]}], "totals": [...]}, "timestamp"}`.
- **Страницы:** по `offset`, полная страница (1000 строк) — есть следующая; предел 100 страниц.
  Прерванный день и повтор SKU между страницами (порядок выдачи сдвинулся) — заново (`funnel_restart`).
- **Проверка:** нет `result.data`, строка без SKU — `invalid_response`; `"data": null` — пустой день.
- **Отказ после данных:** тот же 400 дню, у которого уже есть ревизия с данными, — `funnel_refused`
  (`failed_permanent`, ERROR): данные служебной страницей не заменяются. Тариф закончился либо Ozon
  закрыл одну из метрик всем — проверить метрики по одной.
- **Факты:** публикуется в Symfony (`source-fact-envelope`): запись — строка SKU, ключ
  `ozon:analytics.funnel:{sku}`; служебная страница — одна запись `ozon:analytics.funnel:unavailable`.
  Порядок метрик запроса (`FunnelMetrics`) — часть контракта: `MarketplaceFunnel` разбирает их по позиции.
- **Ревизии:** в ответе есть `timestamp`; если это время формирования, каждое перечитывание даёт
  новую ревизию при тех же цифрах — ревизия воронки не означает изменение данных (не проверено).
- **`period_key`:** день МСК. Догон — 30 дней до вчера; хвост 7 дней перечитывается раз в сутки
  (отмены, возвраты и доставки Ozon пишет на день заказа). Задержка появления дня не измерена:
  ранний пустой ответ исправит перечитывание хвоста.
- **Журнал:** INFO «funnel read» — страниц, строк.
- **Включение:** Symfony `ozon_fetcher.search_analytics_companies`; снимок остатков не нужен.

### `ozon.returns` — `POST /v1/returns/list`

Возвраты и отмены построчно по дню МСК логистического возврата
(`docs/tasks/marketplace-data-ingestion/stages/ozon-10-returns.md`).

- **Запрос:** `{"filter": {"logistic_return_date": {"time_from": "DT00:00:00+03:00", "time_to":
  "DT23:59:59.999999999+03:00"}}, "limit": 500, "last_id": 0}`; `limit` в `(0, 500]`. Границы фильтра
  включительные, с миллисекундами (живая проверка): `23:59:59` отрезал бы последнюю секунду суток.
- **Ответ** (живой, 24.10.2026): `{"returns": [...], "has_next": bool}`; возврат — `id`, `type`,
  `schema`, `return_reason_name`, `order_id`, `order_number`, `posting_number`, `product`, `logistic`,
  `visual`, `compensation_status`, `storage`, `place`, `target_place`, `exemplars`, `additional_info`,
  `clearing_id`, `return_clearing_id`, `source_id`, `courier_delivery`, `company_id`. Персональных
  данных покупателя нет (адреса — складов Ozon).
- **Пагинация:** `last_id` = `id` последнего возврата страницы, до `has_next: false`; курсор задачи —
  `last_id`. **Порядок `id` не гарантирован**: у кабинета с FBS `id` внутри страницы не по
  возрастанию (прод 24.10.2026). Пустая страница с `has_next`, `last_id` не сдвинулся, повтор `id`
  в дне, возврат вне запрошенного дня МСК, нет `returns`/`has_next` — `invalid_response`; потолок
  1000 страниц.
- **План:** догон с 01.08.2026 до вчера (история API глубже), перечитывание 30 дней раз в сутки
  (статус и компенсация меняются неделями); сегодня не грузится.
- **Журнал:** INFO «returns read» — страниц, возвратов; смена формы ответа — WARNING.
- **Включение:** Symfony `ozon_fetcher.returns_companies` (ключ seller).

### `ozon.actions`, `ozon.supplies`, `ozon.clusters` — снимки акций, поставок в пути, кластеров

Снимки дня с 05:00 (`docs/tasks/marketplace-data-ingestion/stages/ozon-11-actions-supplies-clusters.md`).
Все ответы снимка — страницы raw по порядку; прерванный снимок (429, сбой) начинается заново
(`snapshot_restart`), страницы разных моментов не смешиваются; потолок 1000 страниц на снимок.

- **`ozon.actions`:** `GET /v1/actions` (`POST` — 405) → `{"result": [...]}` (акция — `id`, `title`,
  `action_type`, даты, `is_participating`, счётчики товаров, скидка, …); по каждой акции (по
  возрастанию `id`) `POST /v1/actions/products` (участники) и `/v1/actions/candidates` (кандидаты):
  `{"action_id", "limit": 1000, "last_id"}` → `{"result": {"products", "total", "last_id"}}`. Конец —
  пустая страница (у малого кабинета последняя страница с товарами отдаёт непустой `last_id`) или
  страница без `last_id`, если набрано ровно `total`; без `last_id` при другом числе и `last_id`, не
  сдвинувшийся, — `invalid_response`.
- **`ozon.supplies`:** активные заявки — `POST /v3/supply-order/list` (`filter.states` обязательны:
  `DATA_FILLING`, `READY_TO_SUPPLY`, `ACCEPTED_AT_SUPPLY_WAREHOUSE`, `IN_TRANSIT`,
  `ACCEPTANCE_AT_STORAGE_WAREHOUSE`, `REPORTS_CONFIRMATION_AWAITING`, `REPORT_REJECTED`; `limit` 100;
  `last_id` до `""`); детали — `POST /v3/supply-order/get` (≤ 50 `order_ids`); состав —
  `POST /v1/supply-order/bundle` (`limit` ≤ 100, до `has_next: false`) — **по одной поставке**: на
  несколько `bundle_ids` (до 100) Ozon сводит позиции по SKU без разбивки по поставкам (3 поставки —
  9 строк вместе, 4 + 6 + 6 по отдельности, количество то же; 24.10.2026).
  Неизвестный `bundle_id` — 400 `code 9` «Bundles … not found» (поставку отменили) — снимок заново.
- **`ozon.clusters`:** `POST /v1/cluster/list` с `cluster_type` `CLUSTER_TYPE_OZON` и
  `CLUSTER_TYPE_CIS` (без типа — 400) → кластеры, логистические кластеры, склады Ozon (Россия — 22 и
  1340, СНГ — 5 и 39 на 24.10). `/v1/warehouse/list` — 400 `obsolete method`.
- **`code 9`:** снятым методом считается только `code 9` с текстом «obsolete» или без текста:
  `code 9` — общий FAILED_PRECONDITION Ozon.
- **Журнал:** INFO «reference snapshot read» — страниц и числа (акций, участников, кандидатов;
  заявок, поставок, позиций; кластеров, складов).
- **Включение:** Symfony `ozon_fetcher.reference_companies` (ключ seller).

## Ozon Performance API (реклама)

Хост `https://api-performance.ozon.ru` (`OZON_PERFORMANCE_BASE_URL`), пакет `internal/ozonperf`
(`docs/tasks/marketplace-data-ingestion/stages/ozon-6-ads-sync.md`).

- **Токен:** `POST /api/client/token`, `{"client_id","client_secret","grant_type":"client_credentials"}`
  → `access_token`, `expires_in`; кэш по `client_id` в памяти на `expires_in − 5 мин` (не меньше 1 мин),
  параллельные задачи ждут один запрос; 400/401/403 на токене — `auth`, 429 — `rate_limit`, 5xx —
  `transient`. Запросы — `Authorization: Bearer`; 401 — новый токен и один повтор.
- **Журнал:** «ozon performance request» — endpoint без query, статус, время; токен, секрет и тело —
  никогда.
- **Слот:** одна `running`-задача на (кабинет, семейство `ozon.ads.*`) — параллельно с задачей seller
  (миграция 00006); пауза кабинета по отказу ключа seller рекламу не останавливает, отказ ключа
  Performance — пауза только задачи рекламы (`AuthRetryPause`, со второго подряд — `AuthSuspend` + ERROR).

### `ozon.ads.campaigns` — `GET /api/client/campaign`

Список всех кампаний аккаунта (все типы и состояния). Снимок дня: `period_key` — день МСК загрузки,
с 01:00, прошедший день — `snapshot_missed`. Проверка — объект с массивом `list`.

### `ozon.ads.expense`, `ozon.ads.daily` — `GET /api/client/statistics/expense/json`, `/api/client/statistics/daily/json`

Расход аккаунта и дневная статистика по кампаниям за день: `dateFrom = dateTo = period_key`.
Дни с 01.10.2026 (догон), вчера — с 01:00, перечитывание 14 дней раз в сутки (`ads_tail`).
Проверяется только JSON-объект или массив.

**Живая форма** (22.10.2026, журнал «ads page shape» — имена полей без значений):
- кампании — `{list, total}`, кампания: `id`, `title`, `state`, `advObjectType`, `fromDate`, `toDate`,
  `budget`, `dailyBudget`, `weeklyBudget`, `budgetType`, `expenseStrategy`, `placement`,
  `PaymentType`, `ProductAdvPlacements`, `autopilot`, `createdAt`, `updatedAt`, …; JSON;
- расход — `{rows}`, строка: `id`, `title`, `date`, `moneySpent`, `bonusSpent`, `prepaymentSpent`;
  `application/json; charset=utf-8`;
- дневная статистика — `{rows}`, строка: `id`, `title`, `date`, `views`, `clicks`, `moneySpent`,
  `orders`, `ordersMoney`; `application/json; charset=utf-8`.

### `ozon.ads.statistics`, `ozon.ads.statistics.tail` — асинхронный отчёт `POST /api/client/statistics`

Отчёт по товарам кампаний (`docs/tasks/marketplace-data-ingestion/stages/ozon-7-ads-reports.md`).

- **Заказ:** `{"campaigns": [≤ 10 id], "from": "D−1T21:00:00Z", "to": "DT20:59:59Z", "groupBy": "DATE"}`
  (дни МСК → UTC) → `UUID`. `ozon.ads.statistics` — день `period_key` (вчера), `ozon.ads.statistics.tail`
  — 14 дней до `period_key` (день прохода).
- **Статус:** `GET /api/client/statistics/{UUID}` → `state` (`NOT_STARTED`/`IN_PROGRESS` — ждать, `OK`/`READY`
  — готов, `ERROR`/`CANCELLED`/`NOT_FOUND` — ошибка), `link`.
- **Файл:** `GET link` (только хост Performance — Bearer на чужой хост не уходит) или
  `/api/client/statistics/report?UUID=`; ZIP (по сигнатуре `PK`) или CSV — в raw как есть; страница = отчёт порции.
- **Кампании:** SKU из снимка `ozon.ads.campaigns` дня исполнения; только с показами, кликами или
  расходом в днях отчёта по raw `ozon.ads.daily` (строки `rows`/`list` с `id`); форма незнакома или
  день не загружен — все SKU (как Symfony). Нет кампаний — служебная страница `{"reports":[]}`.
- **Курсор:** `отпечаток порций:порция:UUID:время заказа:ошибок подряд` — пишется сразу после заказа;
  рестарт опрашивает тот же UUID.
- **Окно заказа:** 00:30–04:00 МСК (задачи ставятся с 01:30 — после расхода и статистики дня); вне
  окна — `report_wait` до следующего окна; опрос и скачивание — в любое время. Пока у кабинета есть
  задача отчётов с UUID — другая не заказывает (`report_busy`, 5 мин).
- **Опрос:** каждые 30 с до 20 мин в попытке, затем `report_pending` (5 мин, UUID сохранён); не готов 3 ч
  — UUID брошен, следующее окно (WARNING). Ошибка Ozon — новый заказ через 30 мин; 3 подряд —
  `report_failed` (`failed_permanent`, ERROR). 429 на заказ — следующее окно, без повтора подряд.

### `ozon.ads.statistics.orders` — отчёты по заказам «Оплаты за заказ»

Два асинхронных отчёта за день `period_key`, оба по всему кабинету (`docs/tasks/ozon-cpo-orders/stages/stage-8.md`):

- `SEARCH_PROMO` — `POST /api/client/statistic/orders/generate` (`from`/`to`; фильтр кампаний Ozon игнорирует);
- `ALL_SKU_PROMO` — `GET /api/client/statistics/all_sku_promo/orders/generate?timeBounds.from=…&timeBounds.to=…`.

Вида кампаний нет в снимке `ozon.ads.campaigns` — отчёт не заказывается; нет обоих — `{"reports":[]}`. CSV `;`:
`Дата`, `ID заказа`, `Номер заказа`, `SKU`, `SKU продвигаемого товара`, …, `Расход, ₽`; у `SEARCH_PROMO` ещё
`Источник заказов`. Статус, файл, курсор и «один отчёт на кабинет» — как у `ozon.ads.statistics`, окно — с 01:31. Заказ — 1
в 120 с на метод. Догон с 01.10.2026, перечитывание: 7 дней — каждые сутки, до 30 — раз в неделю.

Факты расхода (`ozon.ads.expense`) и снимка кампаний (`ozon.ads.campaigns`) публикуются в Symfony с 09.12.2026
(stage-9): строка расхода как есть, у кампаний — только `id`, `advObjectType`, `state`, архивные пропускаются.

### Вторая волна (не в первой)

- Прочие финансовые отчёты (компенсации, cash-flow statement и т. п.) — сверка
  перед второй волной.

## Лимиты

### Что известно

- Ozon **не публикует** лимит для финансовых методов в найденных источниках
  (документация Seller API, dev.ozon.ru, публикации о замене v3). Единый
  опубликованный лимит есть только для операций с товарами (30 000 операций в
  минуту, с 24.02.2026) — к финансам не относится.
- На 429 Ozon присылает `Retry-After` (секунды) — использует и Symfony.
- Symfony **не ограничивает** скорость заранее: один воркер `async_sync`
  шлёт запросы подряд и только реагирует на 429/5xx (ретрай транспорта:
  3 попытки, 10 с × 2; для by-day — задержка из `Retry-After`).

### Факт с прода (perf-report 2026-09-17…2026-10-17)

Лог покрывает 10 из 31 дня (файлов за 21 день нет — ротация).

| Показатель | Значение |
|---|---|
| `SyncOzonAccrualByDayMessage` | 339 сообщений, **167 ушли в повтор** (49 %), 0 провалов |
| `api_fetch` Ozon | 339 событий, 785 вызовов, 167 ошибок; p50 70 мс, p95 821 мс |
| Параллельность | 1 воркер `async_sync` на все кабинеты |

Деление 167 повторов на 429 и 5xx в read-only инструментах недоступно
(perf-report не различает статус; warning-логи в GlitchTip не попадают). Вывод
для дефолтов: даже **один последовательный поток на все кабинеты** почти в
половине случаев упирается во временные отказы — лимит финансовых методов
низкий, сервису нужен лимит до запроса, а не только реакция на 429. Разбивку
по статусам даст собственная телеметрия сервиса (этап 12) — первая точка
пересмотра дефолтов.

### Дефолты сервиса (вариант A)

Консервативные стартовые значения на пару `(connection_ref, endpoint)`;
уточняются по телеметрии. Адаптация на 429 (÷2, рост после серии успехов)
работает в пределах `[пол; потолок]`.

| Endpoint | Старт, запросов/с | Пол | Потолок | Пауза на 429 без `Retry-After` | Основание |
|---|---|---|---|---|---|
| `/v1/finance/accrual/by-day` | 0.3 | 0.05 | 2 | 10 с | **по замеру**: реальный кабинет 17.10.2026 — 429 уже при 0,3 запроса/с (3 из 85 запросов, лимитер дошёл до 0,1); на проде 49 % повторов при 1 потоке |
| `/v1/finance/accrual/types` | 0.2 | 0.05 | 1 | 60 с | **консервативно**; 1 вызов в сутки, скорость не важна |
| `/v1/report/finance/realization/list`, `…/number/create` | 0.2 | 0.05 | 1 | 900 с | **консервативно**; Symfony ждёт 60–3600 с, по умолчанию 900 с |
| `/v1/finance/mutual-settlement` | 0.1 | 0.02 | 0.5 | 900 с | **консервативно**; генерация отчёта, не подтверждено |
| `/v1/report/info` | 0.5 | 0.1 | 2 | 30 с | **консервативно**; опрос статуса, backoff 2→60 с |
| `/v3/product/list`, `/v3/product/info/list` | 0.2 | 0.05 | 1 | 60 с | каталог — 2–3 запроса на кабинет в сутки |
| `/v4/product/info/stocks` | 0.2 | 0.05 | 1 | 60 с | остатки — 2 запроса на снимок |
| `/v1/analytics/product-queries`, `/v1/analytics/product-queries/details` | 0.2 | 0.2 | 0.2 | 5 с | **по замеру** 24.10.2026: квота общая, у детализации — предел «в секунду» (429 code 8 `You have reached request rate limit per second`); `SharedQuota` |
| `/v1/analytics/data` | 1/60 | 1/60 | 1/60 | 60 с | **консервативно**: исторический предел метода — запрос в минуту на кабинет; новые правила лимита Ozon не замерены |
| `/v1/actions*`, `/v3/supply-order/*`, `/v1/supply-order/bundle`, `/v1/cluster/list` | 0.2 | 0.2 | 0.2 | 5 с | `SharedQuota`: ключ общий; единицы запросов на снимок |
| `/v1/returns/list` | 0.2 | 0.2 | 0.2 | 5 с | `SharedQuota`: ключ общий; страница на день |
| `/v5/product/info/prices`, `/v1/analytics/stocks` | 0.2 | 0.2 | 0.2 | 5 с | **по замеру** 24.10.2026: `ratelimit-remaining` между соседними запросами скачет 49 → 21 → 44 → 32 — квота ключа общая с другими клиентами; `SharedQuota` — 429 только пауза; 2–5 запросов на снимок |
| `/api/client/campaign`, `/api/client/statistics/expense/json`, `/api/client/statistics/daily/json` (Performance) | 0.2 | 0.05 | 1 | 60 с | **консервативно**; лимиты не опубликованы, единицы запросов на кабинет в сутки; пары лимитера — свои (другие endpoint’ы) |
| `/api/client/statistics` (заказ отчёта) | 1/120 | 1/120 | 1/120 | 120 с | разнос заказов как у Symfony; 429 — следующее окно |
| `/api/client/statistics/{UUID}`, `/statistics/report` | 0.5 / 0.2 | 0.1 / 0.05 | 1 | 30 / 60 с | опрос статуса не ограничен Ozon (опыт Symfony) |
| `/v1/finance/accrual/postings` | 0.2 | 0.2 | 0.2 | 5 с | **по замеру** 22.10.2026: квота 50 запросов на окно 5 с **общая для всех клиентов метода** (`ratelimit-remaining` восстанавливается каждые 5 с и пустеет за 1–3 с), 429 с `retry-after: 1`; поэтому `SharedQuota` — 429 только пауза, темп не снижается, шторм не считается |
| `/v3/posting/fbo/list`, `/v4/posting/fbs/list` | 0.2 | 0.05 | 1 | 60 с | **консервативно**: ключ кабинета общий с Symfony, пока тот не отключён; 19.10 перед отключением старых методов — фаза 429 |

Объём при дефолтах: первичная загрузка — 77 дней by-day по 1 странице
(замер 17.10.2026) ≈ 4–15 мин на кабинет при 0,3…0,1 запроса/с; ежедневный
хвост — 4 запроса. Низкий старт по времени почти ничего не стоит.

Отправления: самый крупный кабинет (≈ 750 FBO в день) — ≈ 8 страниц на день; сегодня
каждый час (≈ 190 запросов в сутки) + хвост 30 дней раз в сутки (≈ 240) ≈ 430 запросов,
≈ 36 мин при 0,2 запроса/с. FBS без отправлений — 1 запрос на день.

### Замер на реальном кабинете (17.10.2026, ООО «Вумджой», тестовый ключ)

| Ресурс | Результат |
|---|---|
| by-day | 77 дней `done`, каждый день — 1 страница 100–180 КБ; 3 ответа 429 при 0,3 запроса/с |
| accrual-types | `done`, 14 КБ |
| realization | M-1 и M-2 `done`, 510–580 КБ |
| mutual-settlement | M-1 и M-2 `done`: заказ → `/v1/report/info` → файл; **XLSX** (zip, `xl/workbook.xml`, 1 лист), 9–10 КБ, `Content-Type: application/octet-stream`, ~3 с |

Форма ответов, разобранная по коду Symfony, подтверждена; raw 12 МБ → 675 КБ в S3.

### Списки отправлений на реальном кабинете (21.10.2026, тестовый ключ только для чтения)

| Проверка | Результат |
|---|---|
| FBO v3, день 19.10 МСК | 2 страницы: 100 (`has_next: true`, курсор 40 символов) + 5 (`has_next: false`, `cursor: ""`) |
| FBS v4, тот же день | 200, `postings: []`, `has_next: false` (у кабинета нет FBS) |
| `limit: 101` | 400 `code 3`, `value must be inside range (0, 100]` — оба метода |
| `last_changed_status_date` без `since/to` | 400 `code 3` — оба метода |
| `last_changed_status_date` + `since/to` (FBO) | фильтр игнорируется: 2 348 = 2 348 за 30 дней |

### Классы ответов

| Ответ | Класс |
|---|---|
| 200 + ожидаемая форма | успех |
| realization: пустой `reports` или CSV без строк / 404 на заказ месячного отчёта / `report/info` не `success` | `not_ready` |
| 429 | `rate_limit` |
| 5xx, таймаут, сеть | `transient` |
| 401, 403 | `auth` |
| 400 `{"code": 9, "message": "obsolete method cannot be used"}` | `obsolete_endpoint` |
| прочий 4xx | `invalid_request` (ошибка задачи); `message` Ozon — в тексте ошибки задачи |
| 200 + неожиданная форма, повтор курсора, лимит страниц, полная страница без признака продолжения | `invalid_response` |

## Ссылки

- [Документация Ozon Seller API](https://docs.ozon.ru/api/seller)
- [Хабр: «Ozon выключил финансовый API…»](https://habr.com/ru/articles/1086658/) — замена v3, форма by-day и postings
- [dev.ozon.ru: лимиты на операции с товарами](https://dev.ozon.ru/news/652-Novye-limity-na-operatsii-s-tovarami-v-Seller-API/)

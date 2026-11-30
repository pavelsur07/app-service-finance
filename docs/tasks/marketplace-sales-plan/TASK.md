# План-Факт продаж маркетплейсов (РнП) — план задачи

Статус: этап 0 (проверка данных на проде) выполнен 30.11.2026 — [`stages/stage-0.md`](stages/stage-0.md).
Этапы 1–6 не начаты, ждут подтверждения плана Владельцем.

Класс задачи: **Large** (два новых модуля, миграции, канал фактов, сервисы Go). Каждый этап —
отдельный PR, начинается с плана этапа из четырёх частей в `stages/stage-N.md` и с тестов.
PR с миграцией выпускается отдельным релизом (`docs/workflow/release.md`).

## 1. Задача

Продавец планирует продажи по дням на каждый товар и сверяет план с фактом за день, неделю и месяц.
«Заказано» и «Выкуплено» учитываются раздельно. Факт собирается **когортой по дню заказа**: заказ дня D
и всё, что с ним случилось позже (выкуп, отмена), относится к дню D.

Исходное состояние (проверено 30.11.2026, `stages/stage-0.md`):

- Заказы Ozon грузятся в сырьё `ozon-fetcher` с 18.10.2026, в Symfony фактами не попадают.
- Заказы WB грузит только легаси `Ingestion` — без цены до СПП и почти без привязки к листингам.
- Выкупы WB с номером заказа (`srid`) уже есть в фактах отчёта о реализации.
- Плана продаж нет нигде; `BudgetLineSource::SALES_PLAN` в бюджете ОПиУ зарезервирован под этот модуль.

## 2. Что считаем результатом

1. В меню «Маркетплейсы» есть пункт «План-Факт» с вкладками «РнП» и «План».
2. План хранится по дням на листинг: заказано (шт, ₽ до СПП), выкуплено (шт, ₽ до СПП), себестоимость.
3. Факт по дню заказа: заказано, выкуплено, в пути, отменено — по Ozon и WB из нового контура
   (факты сервисов → модуль заказов), без чтения легаси `Ingestion`.
4. Экран РнП сворачивает дни в недели и месяцы, показывает отклонение, % выполнения, план к текущей
   дате и прогноз месяца, отдельно помечает незакрытые когорты.
5. Количество заказов сходится с воронкой и кабинетом, сумма выкупа Ozon — с начислениями.

## 3. Принятые решения

| № | Решение | Основание |
|---|---|---|
| 1 | Два модуля: `MarketplaceOrders` (заказы, факт) и `MarketplaceSalesPlan` (план, экран) | у заказов и плана разные причины изменений; заказы нужны не только плану |
| 2 | Ключ плана — `(company_id, listing_id, plan_date)`, без кабинета | подключение продавца одно на маркетплейс (unique в `marketplace_connections`), листинг принадлежит маркетплейсу |
| 3 | В БД — штуки и суммы в копейках; средний чек и себестоимость единицы только на вводе и выводе | среднее средних при свёртке неверно |
| 4 | Факт — когорта по дню заказа (день МСК) | решение Владельца |
| 5 | Выкуп Ozon — статус отправления `delivered`; выкуп WB — строка «Продажа» отчёта о реализации с тем же `srid` | у WB в заказах есть только признак отмены; у Ozon 98,9 % «доставлено» имеют начисление продажи |
| 6 | Когорта закрыта через 30 дней после дня заказа | p99 выкупа: Ozon 17 дней, WB 25; хвост перечитывания заказов — 30 дней |
| 7 | Листинг определяется при чтении, в строке заказа хранится SKU маркетплейса (и размер у WB) | листинг, заведённый позже заказа, подхватывается без повторного перевода (образец — `MarketplaceFunnel`) |
| 8 | Заказы публикуются фактами урезанной записью без меняющихся полей | иначе каждое перечитывание создаёт новую версию факта; `sf_fact` уже 547 МБ |
| 9 | Версий плана нет: одна действующая запись на ячейку | MVP; версии — когда понадобится «план на 1-е число» |
| 10 | Легаси `Ingestion` не читаем и не развиваем | решение Владельца 13.11.2026 |

## 4. Данные

### 4.1. Источники факта

| Что | Ozon | WB |
|---|---|---|
| Заказ, дата, количество | факты `ozon.orders.fbo`, `ozon.orders.fbs` (этап 2) | факты `wb.orders` (этап 5) |
| Цена до СПП за единицу | `products[].price` отправления (= `seller_price`, сверено на 26 420 строках) | `priceWithDisc` заказа |
| Отмена | статус `cancelled`, `cancelled_from_split_pending`, `returning`, `returned` | `isCancel` |
| Выкуп | статус `delivered` | факт `wb.finance.sales-report.daily`, `docTypeName = Продажа`, тот же `srid` |
| Сумма выкупа | цена заказа × количество | `retailPriceWithDisc` × количество из отчёта |
| Себестоимость единицы | `MarketplaceFacade::getCostPricesForListingsOnDate()` на день заказа | то же |
| Глубина | с 18.10.2026 | до 90 дней назад от запуска (глубина statistics-api) |

### 4.2. Таблицы

**`msp_plan_day`** (`MarketplaceSalesPlan`) — ячейка плана.

| Колонка | Тип | Правило |
|---|---|---|
| `id` | uuid v7 | |
| `company_id`, `listing_id` | uuid | скаляры, без связей |
| `channel` | varchar(16) | `ozon` / `wildberries` — копия маркетплейса листинга для фильтра |
| `plan_date` | date | |
| `ordered_qty`, `buyout_qty` | int | ≥ 0; `buyout_qty ≤ ordered_qty` |
| `ordered_amount_minor`, `buyout_amount_minor`, `cost_amount_minor` | `money_amount_minor` | ≥ 0; 0 при нулевом количестве |
| `updated_at` | timestamp | |

Unique `uniq_msp_plan_day_cell (company_id, listing_id, plan_date)`, индекс `(company_id, plan_date)`.
Ячейка из одних нулей строку удаляет.

**`mord_line`** (`MarketplaceOrders`) — строка заказа.

| Колонка | Тип | Правило |
|---|---|---|
| `company_id`, `channel`, `order_ref`, `line_key` | PK | `order_ref` — номер отправления Ozon или `srid` WB; `line_key` — SKU внутри отправления, у WB — `''` |
| `connection_ref`, `source`, `period_date` | varchar(64), varchar(16), date | ключ замены дня; `source`: `fbo`, `fbs`, `orders` |
| `order_date` | date | день заказа МСК |
| `marketplace_sku`, `size` | varchar(64) | `size` у Ozon — `''` |
| `quantity`, `price_minor` | int, `money_amount_minor` | цена до СПП за единицу |
| `status`, `raw_status` | varchar(16), varchar(64) | `ordered` / `delivered` / `cancelled` |

Индексы `(company_id, order_date)` и `(company_id, channel, connection_ref, source, period_date)`.

**`mord_day`** — состояние перевода дня: PK `(company_id, channel, connection_ref, source, period_date)`,
`facts_revision`, `rules_version`, `row_count`, `control_qty`, `control_amount_minor`, `translated_at`.

**`mord_buyout`** (этап 6) — выкуп WB: PK `(company_id, channel, order_ref, source_key)`, `period_date`
(день отчёта), `sale_date`, `quantity`, `amount_minor`.

Запись всех таблиц `mord_*` — заменой дня под `pg_advisory_xact_lock` (образец `FunnelStore::replaceDay`).

## 5. Формулы

- Средний чек = сумма / шт; % выкупа = выкуплено шт / заказано шт; при нулевом знаменателе — «—».
- Валовая прибыль по выкупу = сумма выкупа − себестоимость выкупа.
- В пути = заказано − выкуплено − отменено.
- Отклонение = факт − план; % выполнения = факт / план.
- План к дате = план за дни периода по вчера включительно.
- Прогноз заказов периода = факт по вчера + план оставшихся дней.
- Прогноз выкупа периода = выкуплено + округл(в пути × плановый % выкупа строки) + план выкупа оставшихся дней.
- Когорта дня D не закрыта, пока `D ≥ сегодня − 30`; период не закрыт, если не закрыт его последний день.
- Раскладка месяца по дням (`MonthSpread`): в день `i` из `N` попадает
  `floor((i+1)·Q/N) − floor(i·Q/N)` штук заказа; выкуп дня — приращение `floor(заказано_нарастающим × B/Q)`.
  Сумма по дням равна `Q` и `B`, выкуп дня не больше заказа дня.

## 6. Этапы

Этапы 1 и 2 независимы. После этапа 4 экран работает по Ozon, после этапа 6 — по обоим маркетплейсам.

### Этап 1. План: модуль `MarketplaceSalesPlan` — HIGH-LOCAL (новый модуль, миграция)

Что делаем: хранение плана, запись пачкой, вкладка «План» (`/marketplace/sales-plan/plan`,
`marketplace_sales_plan_plan`), импорт и экспорт xlsx, пункт меню.

- `Entity/SalesPlanDay` + Builder в `tests/Builders/MarketplaceSalesPlan/`; миграция `msp_plan_day`.
- `Domain/MonthSpread::spread(int $ordered, int $buyout, int $days): list<array{ordered:int, buyout:int}>`.
- `Application/SaveSalesPlanAction::__invoke(SaveSalesPlanCommand): int` — пачка до 10 000 ячеек целиком
  или никак; `wrapInTransaction` + `pg_advisory_xact_lock('msp_plan:' || company_id)`; запись
  `INSERT … ON CONFLICT (company_id, listing_id, plan_date) DO UPDATE`, нулевые ячейки — `DELETE`
  (образец — `Budget/Application/SaveBudgetLinesAction`, `BudgetLinesWriter`).
- `Application/FillSalesPlanMonthAction` — месяц, листинги, заказано шт за месяц, чек, % выкупа,
  себестоимость единицы → ячейки через `MonthSpread`.
- `Application/ImportSalesPlanAction` + `Infrastructure/Xlsx/SalesPlanXlsxReader|Writer` (OpenSpout):
  предпросмотр (новых, изменённых, без изменений, ошибки по строкам) → применение с отпечатком
  предпросмотра (образец — `Marketplace/Application/ImportListingTagsAction`). Ключ строки файла —
  «ID листинга» + «Дата»; все ячейки пишутся текстом; файл до 60 000 строк.
- Листинги, теги, названия — `MarketplaceFacade::getActiveListings()`, `getListingsMetaByIds()`,
  `ListingTagFacade`; себестоимость для подстановки в выгрузку — `getCostPricesForListingsOnDate()`.
- Конфигурация: `routes.yaml`, `doctrine.yaml`, `ModuleAccessMap` (`Module::MARKETPLACE`, запись —
  `MARKETPLACE_WRITE`), phpat-правило границ модуля, раздел в `ARCHITECTURE.md`.
- Меню: `partials/_sidebar_marketplace.html.twig` — пункт «План-Факт», маршруты `marketplace_sales_plan_*`
  исключить из `mp_charges_active`. Вкладки — `partials/_tabs.html.twig`.

Тесты (первыми): `MonthSpreadTest` — 100 шт на 30 дней даёт сумму 100 и разброс дня не больше 1;
`spread(5, 2, 10)` не даёт дня с выкупом без заказа; `SaveSalesPlanActionTest` — запись, повтор той же
пачки (то же число строк), чужой листинг отклонён, `buyout_qty > ordered_qty` отклонён, два
одновременных вызова не теряют ячейки; `ImportSalesPlanActionTest` — повторный импорт файла ничего не
меняет, устаревший отпечаток отклонён; функциональный тест страницы — план другой компании не виден.

Чек-лист приёмки:
- [ ] Заполнение месяца: сумма дней равна введённому количеству, чек месяца равен введённому.
- [ ] Выгрузка → правка одного дня → загрузка: предпросмотр показывает одну изменённую ячейку.
- [ ] Повторная загрузка того же файла: «изменений нет», число строк в `msp_plan_day` прежнее.
- [ ] Пользователь без `MARKETPLACE_WRITE` план не меняет; план другой компании недоступен.
- [ ] `make site-stan`, `site-cs-check`, `site-test-unit` — зелёные; baseline не вырос.

### Этап 2. Заказы Ozon фактами — MEDIUM (`services/`, контракт)

Что делаем: `ozon-fetcher` публикует уже загружаемые отправления фактами.

- `services/ozon-fetcher/internal/facts/orders.go`: `splitOrders(page []byte) ([]fkhttp.FactRecord, error)`,
  ключ `ozon:orders:{posting_number}`, запись —
  `{"posting_number","status","created_at","products":[{"sku","offer_id","quantity","price"}]}`.
  Другие поля отправления в запись не идут (подстатус, аналитика, финансовый блок, данные покупателя).
- Форма `products[]` новых методов в `ozon-api.md` не описана: товар без `price` публикуется с
  `"price": null`, а не роняет страницу; найденная форма записывается в `ozon-api.md`.
- `facts.Resources` += `ozon.orders.fbo`, `ozon.orders.fbs`; ветка в `Split`.
- Миграция `ozonstore/migrations/00011_publish_orders_facts.sql` — постановка в outbox уже загруженных
  дней (образец `00010_publish_funnel_facts.sql`).
- Контракт `services/_contracts/source-fact-envelope/v1`: строки в таблице `source_key` README,
  `CHANGELOG` v1.7.0 «новые ресурсы заказов Ozon, форма не менялась».
- Symfony: `SourceFactsGatewayFacade::RESOURCES['ozon-fetcher']` += оба ресурса; список в `ARCHITECTURE.md`.
- Формат сырья и исполнитель заказов не меняются: сырьё читает `ozon.finance.accrual-postings`.

Тесты (первыми): `facts/orders_test.go` — страница с двумя отправлениями даёт две записи с ожидаемыми
ключами; запись не зависит от полей вне списка (изменение `substatus` не меняет хеш); отправление без
`posting_number` — ошибка страницы; товар без `price` — запись с `null`; пустая страница — ноль записей;
эталонные тесты `httpapi` и `planner` проходят без `-update`.

Чек-лист приёмки (после деплоя, только чтение):
- [ ] В `sf_period` есть `ozon.orders.fbo` и `.fbs` по 4 кабинетам с 18.10.2026, карантина нет.
- [ ] По каждому кабинету в `sf_period` есть каждый день с 18.10.2026; число отправлений дня
      сопоставлено с `mfn_row.orders` и записано.
- [ ] Гейт `app:source-facts:health-check` зелёный.
- [ ] `price` заполнена у всех товаров действующих фактов; цена × количество равна `seller_price` ×
      количество начисления не реже чем в 99 % совпавших пар «отправление × SKU» (запрос 1 из
      `stages/stage-0.md` §8, источник заказов — `sf_fact`). Иначе этап 3 не начинается.
- [ ] Замерен прирост `sf_fact` за 7 дней (строк и МБ) и записан в `stages/stage-2.md`.

### Этап 3. Модуль `MarketplaceOrders`, перевод Ozon — HIGH-LOCAL (новый модуль, миграция)

Что делаем: строки заказов из фактов, Facade для чтения когорт, гейт.

- `Domain/OrderStatus` (enum `ordered`, `delivered`, `cancelled`); `Domain/OzonOrderStatusPolicy::map(string $raw): OrderStatus` —
  `delivered` → выкуп; `cancelled`, `cancelled_from_split_pending`, `returning`, `returned` → отмена;
  остальное → в пути. Словарь известных статусов — из `Ingestion/Domain/Service/IngestOrderStatusMapper`
  (читать, не импортировать); статус вне словаря — в пути и в отчёт гейта.
- `Domain/OzonOrderTranslator::translate(array $payload, string $periodDate): list<OrderLine>` —
  отправление, чей день `created_at` по МСК не равен `periodDate`, пропускается; одинаковые SKU внутри
  отправления складываются.
- `Infrastructure/Query/OrdersStore::replaceDay(...)`, `dayStates()`; `Command/TranslateOrdersCommand`
  (`app:marketplace-orders:translate`, cron `*/15` со сдвигом после `app:source-facts:pull`);
  `Command/OrdersHealthCheckCommand` (cron раз в сутки): непереведённые дни, расхождение контрольных
  сумм, статусы вне словаря. Гейт описать в `docs/workflow/health-gates.md`.
- `Facade/MarketplaceOrdersFacadeInterface` + `MarketplaceOrdersFacade`:
  `cohortRows(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to, ?string $channel = null): list<OrderCohortRow>`
  и `coverage(string $companyId): list<OrdersCoverage>`.
  `OrderCohortRow`: `channel`, `orderDate`, `marketplaceSku`, `size`, `orderedQty`, `orderedAmountMinor`,
  `deliveredQty`, `deliveredAmountMinor`, `cancelledQty`, `inTransitQty`. Только чтение, транзакций нет.
- Зависимости модуля: `MarketplaceRawFacts\Facade`, `Shared`. phpat-правило + запись в `MODULES_WITH_FACADE`.

Тесты (первыми): `OzonOrderStatusPolicyTest` — все ветки; `OzonOrderTranslatorTest` — два товара в
отправлении, количество 3 (сумма = цена × 3), отправление чужого дня пропущено, повтор SKU сложен;
`TranslateOrdersCommandTest` — новая ревизия заменяет день, повторный запуск ничего не меняет,
отправление на границе суток есть ровно в одном дне, статус вне словаря попадает в отчёт гейта;
`MarketplaceOrdersFacadeTest` — когорта другой
компании не возвращается, `inTransitQty = ordered − delivered − cancelled`.

Чек-лист приёмки (после деплоя):
- [ ] Расхождение заказов дня с воронкой `mfn_row.orders` на закрытых днях замерено и записано;
      больше 5 % — причина разобрана до закрытия этапа.
- [ ] Не меньше 98 % отправлений со статусом «выкуплено» за закрытый месяц имеют начисление продажи
      (сверка по номеру отправления).
- [ ] Гейт `app:marketplace-orders:health-check` зелёный две ночи подряд.

### Этап 4. Экран РнП — MEDIUM (UI на существующих образцах)

Что делаем: вкладка «РнП» (`/marketplace/sales-plan`, `marketplace_sales_plan_report`), экспорт xlsx.

- `Application/Service/SalesPlanFactBuilder::build(string $companyId, SalesPlanFactFilter $filter): SalesPlanFactReport`:
  план из своей таблицы, факт из `MarketplaceOrdersFacadeInterface::cohortRows()`, листинг по SKU —
  `MarketplaceFacade::findListingsByMarketplaceSkus()` (у WB — по размеру), себестоимость факта —
  выкуплено шт × цена на день заказа.
- `Domain/PlanFactCell` — формулы раздела 5 (отклонение, % выполнения, деление на ноль).
- Фильтр: период (пресеты `partials/_period_presets.html.twig`), шаг `day` / `week` (ISO, пн–вс) /
  `month`, маркетплейс, поиск по товару, теги. Период — не больше 366 дней.
- Строки: листинг; «Вне плана» — листинги с фактом без плана; «Без листинга» — заказы, чей SKU не найден;
  итог. Незакрытые периоды помечены «дозревает», рядом «в пути, шт».
- Экспорт `?format=xlsx` (образец `SkuEconomicsXlsxExporter`).

Тесты (первыми): `PlanFactCellTest` — план 0 и факт 5 дают «—» в процентах, а не ошибку;
`SalesPlanFactBuilderTest` — неделя на стыке месяцев равна сумме своих дней, месяц равен сумме дней,
листинг без плана попадает во «Вне плана», заказ без листинга — в «Без листинга», итог равен сумме
строк; функциональный тест страницы — чужая компания, пустой план, пустой факт.

Чек-лист приёмки:
- [ ] День, неделя и месяц одной и той же когорты дают одинаковый итог.
- [ ] Итог «Заказано» экрана равен итогу `cohortRows()` за период.
- [ ] Последние 30 дней помечены «дозревает»; % выполнения выкупа по ним не окрашен как провал.
- [ ] Отчёт за месяц по компании с 950 листингами открывается быстрее 3 секунд (замер записать).
- [ ] Проверка на проде глазами Владельца: один товар, один день — заказы и сумма совпадают с кабинетом Ozon.

### Этап 5. `wb.orders` в `wb-fetcher` — MEDIUM (`services/`, контракт)

Что делаем: ресурс заказов statistics-api по образцу заказов Ozon.

- Метод `GET /api/v1/supplier/orders?dateFrom=<день>&flag=1` — все заказы дня МСК; `period_key` — день;
  одна страница сырья `{"schema":"wb-orders-daily-v1","orders":[…]}`.
- План: сегодня — каждый проход планировщика; 30 дней до вчера — раз в сутки; догон до 90 дней — один
  раз низшим приоритетом. Лимит — 1 запрос в 70 секунд на продавца.
- Факты: ключ `wb:orders:{srid}`, запись —
  `{"srid","date","nmId","barcode","techSize","supplierArticle","priceWithDisc","isCancel","cancelDate","warehouseType"}`.
- Контракт: README + `CHANGELOG` v1.8.0; `SourceFactsGatewayFacade::RESOURCES['wb-fetcher']` += `wb.orders`;
  `services/wb-fetcher/docs/wb-api.md` — метод, лимит, глубина, задержка по живому ответу.
- Легаси-строка cron `wildberries_orders_statistics` снимается этим же PR (решение 8.3).

Тесты (первыми): клиент — разбор ответа, 429 с `Retry-After`; `facts` — ключ по `srid`, запись не
зависит от `lastChangeDate`; планировщик — эталон плана дня.

Чек-лист приёмки (после деплоя):
- [ ] Покрытие `wb.orders`: 3 кабинета, 30 дней, сбоев нет; в `sf_period` — те же дни.
- [ ] Расхождение числа заказов дня с `orderCount` воронки на закрытых днях замерено и записано;
      больше 5 % — причина разобрана.
- [ ] В `wb-api.md` записаны поля живого ответа; `priceWithDisc` заказа равен `retailPriceWithDisc`
      продажи не реже чем в 95 % совпавших `srid` (запрос 2 из `stages/stage-0.md` §8), фактическая доля
      записана. Иначе этап 6 не начинается.

### Этап 6. WB в `MarketplaceOrders` — HIGH-LOCAL (миграция)

Что делаем: перевод заказов WB и выкупы по `srid`.

- `Domain/WbOrderTranslator` — строка заказа: `order_ref = srid`, `size = techSize`, цена = `priceWithDisc`,
  статус `cancelled` при `isCancel`, иначе `ordered`.
- `Domain/WbBuyoutTranslator` — из фактов `wb.finance.sales-report.daily` строки `docTypeName = Продажа`
  с количеством больше нуля → `mord_buyout`; сумма = `retailPriceWithDisc` × количество.
- `cohortRows()`: заказ WB с выкупом считается выкупленным, даже если стоит признак отмены; сумма
  выкупа WB — из `mord_buyout`.
- Миграция `mord_buyout`; `TranslateOrdersCommand` переводит оба ресурса WB.

Тесты (первыми): `WbOrderTranslatorTest`, `WbBuyoutTranslatorTest` (возврат и сторно в выкуп не
попадают); `MarketplaceOrdersFacadeTest` — заказ с отменой и продажей считается выкупом; продажа без
заказа в когорту не попадает; повторный перевод дня отчёта не удваивает выкупы.

Чек-лист приёмки (после деплоя):
- [ ] Расхождение выкупов когорты за закрытый месяц с `buyoutCount` воронки замерено и записано;
      больше 5 % — причина разобрана.
- [ ] Доля продаж отчёта без заказа в `mord_line` за последние 30 дней замерена; больше 2 % — разобрана.
- [ ] Экран РнП показывает WB; проверка Владельцем одного товара и дня по кабинету WB.

## 7. На что смотреть в ревью

Случаи, которые план не описывает явно, но которые встретятся первыми. Тест на каждый — в этапе-владельце.

1. Отправление на границе суток приходит в двух днях сырья — в `mord_line` оно одно (этап 3).
2. Количество больше 1 и несколько товаров в отправлении — сумма считается по каждой строке (этап 3).
3. Нулевой план или нулевой факт — «—» вместо процента и среднего чека, без деления на ноль (этап 4).
4. Товар с фактом без плана и заказ без листинга не пропадают из итога (этап 4).
5. Повторная загрузка файла плана и повторный перевод дня не меняют число строк (этапы 1, 3, 6).
6. Новый статус Ozon, которого нет в словаре, не теряет заказ и виден в гейте (этап 3).

## 8. Решения Владельца

Приняты по умолчанию; меняются до начала указанного этапа.

| № | Вопрос | По умолчанию | Этап |
|---|---|---|---|
| 8.1 | План WB — по листингу (карточка × размер) или по карточке | по листингу: себестоимость, теги и «Экономика SKU» живут на листинге; у 43 карточек из 398 есть размеры | 1 |
| 8.2 | Выкуп Ozon — по статусу «доставлено» или по начислению продажи | по статусу: не требует связи с начислениями, расхождение 1,1 % | 3 |
| 8.3 | Снять легаси-cron `wildberries_orders_statistics` при запуске `wb.orders` | снять: потребителей нет, лимит statistics-api общий | 5 |
| 8.4 | Возвраты после выкупа | вне MVP: 1,3 % (Ozon) и 7 % (WB) продаж октября | — |
| 8.5 | Порог сверок с воронкой | 5 %; уточняется по первому замеру — на проде он ещё не снимался | 3, 5, 6 |

## 9. Не входит в MVP

Версии плана и утверждение; факторный анализ (объём / цена / себестоимость); реклама и ДРР; раскладка
по дням недели и сезонности; правка отдельного дня на экране (только через файл и заполнение месяца);
возвраты после выкупа и сторно продаж WB; заказы старше хвоста 30 дней, не дошедшие до исхода
(0,09 % у Ozon); передача плана в бюджет ОПиУ (`BudgetLineSource::SALES_PLAN`); очистка старых версий
в `sf_fact`.

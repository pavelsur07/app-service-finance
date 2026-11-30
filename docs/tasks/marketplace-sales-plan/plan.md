# marketplace-sales-plan: план-факт продаж маркетплейсов по дню заказа

Задача и зафиксированные решения — [`TASK.md`](TASK.md). Замеры на проде — [`stages/stage-0.md`](stages/stage-0.md).
Это технический план: что создаётся, где, с какими интерфейсами и какими тестами проверяется.
Кода реализации здесь нет — его пишет исполнитель этапа, начиная с перечисленных тестов.

Baseline: снимается перед Stage 1 и записывается сюда — `make site-test-unit`, `make site-stan`,
`make site-cs-check`, `make ozon-fetcher-test`. На 30.11.2026 не снимался: код не менялся.

## Общие правила

- Каждый Stage начинается с `stages/stage-N.md` из четырёх частей (задача, результат, что считаем
  выполненным, чек-лист приёмки) и с тестов; итог Stage дописывается в тот же файл. `checkpoint.md`
  заводится при старте Stage 1 (шаблон — `docs/workflow/templates.md`).
- Поставка — четыре PR: A (Stage 1–2), B (Stage 3), C (Stage 4), D (Stage 5). PR A и PR C несут
  миграцию: выпускаются отдельным релизом, запрос Владельцу — по `docs/workflow/release.md`.
- Новые модули — по `docs/workflow/new-module.md`; плюс то, чего в нём нет: префикс в
  `ModuleAccessMap`, phpat-правило в `site/tests/Architecture/ModuleBoundaryRules.php`, раздел в
  `ARCHITECTURE.md`, строка в его таблице модулей и запись в `Changelog`.
- Деньги — копейки в `money_amount_minor`, арифметика через `Shared\Domain\ValueObject\Money` или
  целые; `float` не используется (`PATTERNS.md` §24).
- Легаси (`Ingestion`, `MarketplaceAds`, `Marketplace` кроме фасадов) не меняется и не импортируется.

## Карта модулей и зависимостей

```text
ozon-fetcher ──факты──► MarketplaceRawFacts ◄── wb-fetcher (отчёт о реализации, уже на проде)
                              │ Facade
                              ▼
                      MarketplaceOrders ── Facade ──► MarketplaceSalesPlan ◄── Marketplace\Facade
                      (строки заказов Ozon,           (план, экран РнП)        (листинги, теги,
                       продажи WB по дню заказа)                                себестоимость)
```

| Модуль | Может зависеть от | Не может |
|---|---|---|
| `MarketplaceOrders` | `MarketplaceRawFacts\Facade` (+ его `Application\DTO`), `Shared` | всё остальное, включая `Marketplace` |
| `MarketplaceSalesPlan` | `MarketplaceOrders\Facade` (+ `Application\DTO`), `Marketplace\Facade`, `Company`, `Shared` | `Ingestion`, `MarketplaceRawFacts`, `MarketplaceOzon`, `MarketplaceWb`, `MarketplaceOperations`, `MarketplaceEconomics`, `Finance`, `Cash` |

---

## Stage 1: план продаж хранится и записывается

Risk: HIGH-LOCAL (новый модуль, миграция)
stage_base_commit: записать перед Work item 1.1
Решение: TASK.md №1, 7, 8

Definition of Done:
- Ячейка плана «листинг × день» записывается пачкой, повтор пачки не меняет число строк.
- Месяц раскладывается по дням так, что сумма дней равна введённому количеству.
- Файл xlsx читается в предпросмотр и применяется только с отпечатком этого предпросмотра.
- Модуль зарегистрирован в `doctrine.yaml`, phpat-правило и раздел `ARCHITECTURE.md` добавлены.
- Исключено: контроллеры, шаблоны, меню (Stage 2); Facade модуля (потребителей нет).

### Таблица `msp_plan_day`

| Колонка | Тип | Правило |
|---|---|---|
| `id` | uuid v7 | |
| `company_id`, `listing_id` | uuid | скаляры, без связей |
| `channel` | varchar(16) | `ozon` / `wildberries` — маркетплейс листинга, копия для фильтра |
| `plan_date` | date | день заказа |
| `sales_qty` | int | > 0 (ячейка с нулём штук не хранится) |
| `sales_amount_minor` | `money_amount_minor` | ≥ 0, продажи до СПП |
| `cost_amount_minor` | `money_amount_minor` | ≥ 0, себестоимость продаж |
| `updated_at` | timestamp | |

Unique `uniq_msp_plan_day_cell (company_id, listing_id, plan_date)`; индекс
`idx_msp_plan_day_company_date (company_id, plan_date)`.

### Файлы

| Файл (`site/src/MarketplaceSalesPlan/…`) | Ответственность |
|---|---|
| `Entity/SalesPlanDay.php` | только схема таблицы (`readOnly`, как `MarketplaceFunnel/Entity/FunnelDay`); в коде не создаётся, поэтому Builder не нужен |
| `Domain/MonthSpread.php` | раскладка количества по дням месяца |
| `Domain/SalesPlanCell.php` | ячейка для записи: листинг, день, шт, сумма, себестоимость; инварианты ячейки |
| `Application/Command/SaveSalesPlanCommand.php`, `Application/SaveSalesPlanAction.php` | запись пачки ячеек |
| `Application/Command/FillSalesPlanMonthCommand.php`, `Application/FillSalesPlanMonthAction.php` | заполнение месяца по листингам |
| `Application/Service/SalesPlanWriter.php` | проверка пачки и запись DBAL |
| `Application/DTO/SalesPlanSaveResult.php` | итог записи: записано, удалено, ошибки |
| `Application/DTO/SalesPlanFileRow.php`, `SalesPlanImportResult.php` | строка файла; итог предпросмотра или применения |
| `Application/ImportSalesPlanAction.php` | предпросмотр и применение файла |
| `Infrastructure/Xlsx/SalesPlanXlsxReader.php`, `SalesPlanXlsxWriter.php` | чтение и запись xlsx (OpenSpout) |
| `Infrastructure/Query/SalesPlanQuery.php` | чтение плана: ячейки, свёртка по шагу, итоги месяца |
| `site/migrations/Version<дата>.php` | таблица `msp_plan_day` |

### Интерфейсы

```php
// Domain
MonthSpread::spread(int $total, int $days): array            // list<int>, длина $days, сумма = $total
SalesPlanCell::fromUnitPrices(string $listingId, string $date, int $qty, int $checkMinor, int $unitCostMinor): self
// поля: listingId, date ('Y-m-d'), salesQty, salesAmountMinor = qty × check, costAmountMinor = qty × unitCost

// Application
SaveSalesPlanAction::__invoke(SaveSalesPlanCommand $command): SalesPlanSaveResult
//   SaveSalesPlanCommand(string $companyId, array $cells /* list<SalesPlanCell> */)
//   SalesPlanSaveResult(int $written, int $deleted, array $errors /* list<string>; не пусто — ничего не записано */)
FillSalesPlanMonthAction::__invoke(FillSalesPlanMonthCommand $command): SalesPlanSaveResult
//   FillSalesPlanMonthCommand(string $companyId, array $listingIds, string $month /* 'Y-m' */,
//                             int $salesQty, int $checkMinor, int $unitCostMinor)
ImportSalesPlanAction::__invoke(string $companyId, array $rows /* list<SalesPlanFileRow> */,
                                ?string $applyFingerprint = null): SalesPlanImportResult
//   без отпечатка — предпросмотр; с отпечатком — применение, расхождение → SalesPlanImportOutdatedException

// Infrastructure
SalesPlanQuery::cells(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to,
                      ?string $channel = null, ?array $listingIds = null): array
SalesPlanQuery::byStep(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to, string $step,
                       ?string $channel = null, ?array $listingIds = null): array   // step: day|week|month
SalesPlanXlsxReader::read(string $path): array                 // list<SalesPlanFileRow>
SalesPlanXlsxWriter::write(array $rows, string $outputPath): void
```

### Правила, которые сигнатуры не задают

- **Запись.** `SaveSalesPlanAction` — `wrapInTransaction`, первым запросом
  `pg_advisory_xact_lock(hashtextextended('msp_plan:' || company_id, 0))`. Пачка до 60 000 ячеек
  (предел файла) принимается целиком или отклоняется целиком; ошибка проверки под блокировкой
  возвращается в `SalesPlanSaveResult::$errors`, а не бросается (исключение внутри `wrapInTransaction`
  закрывает EntityManager — как в `Budget/Application/SaveBudgetLinesAction`). Запись — DBAL порциями
  по 500: `INSERT … ON CONFLICT (company_id, listing_id, plan_date) DO UPDATE`; ячейка с нулём штук —
  `DELETE`. Ячейка, встреченная в пачке дважды, — ошибка.
- **Проверка листинга.** Листинг принадлежит компании и активен: `MarketplaceFacade::getListingsMetaByIds
  ($companyId, $ids)`; отсутствующий в ответе ID — ошибка строки. `channel` берётся из `marketplace` листинга.
- **Файл.** Колонки: «ID листинга», «Маркетплейс», «Артикул продавца», «SKU», «Размер», «Название»,
  «Дата», «Продажи, шт», «Средний чек до СПП, ₽», «Себестоимость ед., ₽». Ключ строки — «ID листинга» +
  «Дата»; остальные справочные колонки при чтении игнорируются. Колонки ищутся по заголовку. Все ячейки
  пишутся текстом. Предел — 60 000 строк.
- **Импорт.** Файл меняет только свои ячейки; ячейки, которых в файле нет, не трогаются. Отпечаток —
  хеш от нормализованных строк файла и текущих значений затронутых ячеек (образец —
  `Marketplace/Application/ImportListingTagsAction::fingerprint()`).
- **Деньги из файла.** Рубли с копейками → копейки через `Money::fromString`; запятая и точка как
  разделитель; больше двух знаков после разделителя — ошибка строки.

### Work items

- 1.1 — `stages/stage-1.md`, baseline, каркас модуля: каталоги, `doctrine.yaml`, phpat-правило
  `test_marketplace_sales_plan_dependencies` (таблица зависимостей выше).
- 1.2 — `MonthSpread` и `SalesPlanCell`. Тесты `tests/Unit/MarketplaceSalesPlan/MonthSpreadTest`:
  `spread(100, 30)` — сумма 100, значения только 3 и 4; `spread(0, 31)` — 31 ноль; `spread(5, 30)` —
  пять единиц, остальные нули; `spread(7, 0)` — исключение. `SalesPlanCellTest`: 3 шт × 1 990,00 ₽ →
  сумма 597 000 копеек; отрицательное количество, отрицательная цена, не-UUID листинга, дата не
  `Y-m-d` — исключение; количество 0 допустимо (удаление ячейки).
- 1.3 — `SalesPlanDay` (только схема), миграция. Проверка — `SchemaInSyncWithMigrationsTest` зелёный.
- 1.4 — `SalesPlanWriter`, `SaveSalesPlanAction`. Тесты `tests/Integration/MarketplaceSalesPlan/
  SaveSalesPlanActionTest`: запись двух ячеек; повтор пачки — те же две строки; ячейка с нулём удаляет
  строку; листинг другой компании — пачка отклонена, строк нет; дубль ячейки в пачке — отклонено; два
  одновременных вызова на разные листинги — обе ячейки записаны.
- 1.5 — `FillSalesPlanMonthAction`. Тест: февраль 2027, 28 шт → 28 строк по одной штуке, сумма месяца =
  28 × чек; повторное заполнение тем же количеством не меняет строки; заполнение нулём удаляет месяц листинга.
- 1.6 — `SalesPlanXlsxReader/Writer`, `ImportSalesPlanAction`. Тесты: `SalesPlanFileRoundTripTest` —
  запись → чтение даёт те же строки, SKU с ведущим нулём и значение на «=» сохраняются;
  `ImportSalesPlanActionTest` — предпросмотр считает новые, изменённые и неизменные ячейки и ничего не
  пишет; применение с верным отпечатком пишет; с устаревшим — `SalesPlanImportOutdatedException`;
  повторный импорт того же файла — «изменений нет».
- 1.7 — `SalesPlanQuery`. Тест: неделя на стыке месяцев равна сумме своих дней; план другой компании не
  возвращается.
- 1.8 — `ARCHITECTURE.md`: строка модуля, раздел «MarketplaceSalesPlan», `Changelog`.

Stage checks:
- `make site-test-unit`; точечно — тесты `MarketplaceSalesPlan` из `Integration`.
- PHPStan по каталогам `site/src/MarketplaceSalesPlan` и `site/tests/*/MarketplaceSalesPlan`, `make site-cs-check`.

Reviewer focus:
- Область компании в каждом запросе `SalesPlanQuery` и `SalesPlanWriter`.
- Идемпотентность: повтор пачки и повтор импорта.
- Порядок: блокировка раньше чтения текущих ячеек, чтение раньше записи.

---

## Stage 2: вкладка «План» и пункт меню

Risk: MEDIUM (страницы на существующих образцах)
stage_base_commit: записать перед Work item 2.1
Решение: TASK.md №5. Перед началом — `CLAUDE.frontend.md` и `docs/workflow/twig-conventions.md`.

Definition of Done:
- «Маркетплейсы» → «План-Факт» открывает страницу с вкладками «РнП» и «План»; до Stage 5 вкладка «РнП»
  показывает заглушку «Факт появится после подключения заказов».
- На вкладке «План»: месяц, фильтры, таблица «листинг × итог месяца», заполнение месяца для выбранных
  листингов, выгрузка и загрузка файла с предпросмотром.
- Пользователь без `MARKETPLACE_WRITE` видит план, но не меняет его.
- Исключено: правка отдельного дня на экране.

### Маршруты

| Метод и путь | Имя | Контроллер (`Controller/…`) | Доступ |
|---|---|---|---|
| GET `/marketplace/sales-plan` | `marketplace_sales_plan_report` | `SalesPlanReportController` | `MARKETPLACE_READ` |
| GET `/marketplace/sales-plan/plan` | `marketplace_sales_plan_plan` | `SalesPlanPlanController` | `MARKETPLACE_READ` |
| POST `/marketplace/sales-plan/plan/fill` | `marketplace_sales_plan_fill` | `SalesPlanFillController` | `MARKETPLACE_WRITE` |
| GET `/marketplace/sales-plan/plan/file` | `marketplace_sales_plan_file_export` | `SalesPlanFileExportController` | `MARKETPLACE_READ` |
| POST `/marketplace/sales-plan/plan/file/upload` | `marketplace_sales_plan_file_upload` | `SalesPlanFileUploadController` | `MARKETPLACE_WRITE` |
| POST `/marketplace/sales-plan/plan/file/apply` | `marketplace_sales_plan_file_apply` | `SalesPlanFileApplyController` | `MARKETPLACE_WRITE` |

Каждый контроллер — один `__invoke`, компания — `ActiveCompanyService::getActiveCompany()` первым
действием. POST — с CSRF-токеном. Загрузка: только xlsx, до 10 МБ (месяц по дням на 1 500 листингов —
около 46 тыс. строк; у файла тегов предел 2 МБ и 5 000 строк — здесь его не хватит).

### Файлы

| Файл | Ответственность |
|---|---|
| `site/src/MarketplaceSalesPlan/Controller/*` | шесть контроллеров таблицы выше |
| `Application/Service/SalesPlanPageBuilder.php` | строки вкладки «План»: листинги фильтра + итоги месяца |
| `Application/DTO/SalesPlanPageFilter.php` | месяц, маркетплейс, поиск, теги |
| `site/templates/marketplace_sales_plan/layout.html.twig`, `_tabs.html.twig` | карточка с вкладками (образец — `inventory/layout.html.twig`, `partials/_tabs.html.twig`) |
| `…/plan.html.twig`, `_plan_table.html.twig`, `_modal_fill.html.twig`, `_modal_file.html.twig`, `plan_import.html.twig` | страница, таблица, окна, предпросмотр |
| `…/report_stub.html.twig` | заглушка вкладки «РнП» |
| `site/templates/partials/_sidebar_marketplace.html.twig` | пункт «План-Факт»; маршруты `marketplace_sales_plan_*` исключить из `mp_charges_active` |
| `site/config/routes.yaml`, `site/src/Company/Security/ModuleAccessMap.php` | ресурс контроллеров; `'App\\MarketplaceSalesPlan\\' => Module::MARKETPLACE` |

Листинги страницы: `MarketplaceFacade::getActiveListings($companyId, $marketplace)`, названия и артикулы —
`getListingsMetaByIds()`, теги — `ListingTagFacade::listingIdsByTags()`. Выгрузка подставляет
себестоимость единицы на первый день месяца из `MarketplaceFacade::getCostPricesForListingsOnDate()`,
если в плане её ещё нет. Больше 60 000 строк выгрузки — сообщение «сузьте фильтр».

### Work items

- 2.1 — `stages/stage-2.md`; маршруты, `ModuleAccessMap`, пункт меню, вкладки, заглушка «РнП».
  Тест `tests/Functional/MarketplaceSalesPlan/SalesPlanMenuTest`: пункт меню есть, обе вкладки
  открываются, без `MARKETPLACE_READ` — 403.
- 2.2 — вкладка «План»: фильтр и таблица. Тест `SalesPlanPlanPageTest`: план своей компании виден, чужой
  — нет; пустой план показывает пустое состояние; итог месяца равен сумме дней.
- 2.3 — заполнение месяца. Тест: POST создаёт ячейки и возвращает на страницу; без `MARKETPLACE_WRITE` —
  403; неверный CSRF — отказ; чужой листинг — ошибка формы, строк нет.
- 2.4 — файл: выгрузка, загрузка, предпросмотр, применение. Тест `SalesPlanFileTest`: выгрузка отдаёт
  xlsx с листингами фильтра; загрузка показывает предпросмотр и ничего не пишет; применение пишет;
  повторная отправка формы применения после изменения плана — сообщение «план изменился, загрузите заново».
- 2.5 — `ControllerAccessCoverageTest` и `ModuleAccessMapTest` зелёные; `make site-cs-twig`.

Stage checks:
- Функциональные тесты `MarketplaceSalesPlan`; `make site-cs-twig`; `make site-cs-check`.
- Локальная визуальная проверка страницы (память `local-visual-check`): пустой план, план на 950 листингов.

Reviewer focus:
- Нет запроса к данным раньше получения активной компании; нет `find($id)` без компании.
- Видимые сообщения об ошибках строк файла — на странице, не в подсказке.
- Подсветка меню: «Начисления» не подсвечиваются на новых маршрутах.

---

## Stage 3: заказы Ozon публикуются фактами

Risk: MEDIUM (`services/`, контракт между сервисом и Symfony)
stage_base_commit: записать перед Work item 3.1
Решение: TASK.md №4. Перед началом — `services/AGENTS.md`, `services/go.md`.

Definition of Done:
- `ozon-fetcher` отдаёт `ozon.orders.fbo` и `ozon.orders.fbs` по контракту `source-fact-envelope`,
  включая уже загруженные дни с 18.10.2026.
- Symfony принимает оба ресурса; карантина нет.
- Формат сырья и исполнитель заказов не изменены (сырьё читает `ozon.finance.accrual-postings`).
- Исключено: чтение фактов заказов каким-либо модулем Symfony (Stage 4).

### Запись факта

- Ключ: `ozon:orders:{posting_number}`. Номер проверяется `^[A-Za-z0-9_.-]{1,64}$`; непригодный —
  ошибка страницы.
- `payload`: `{"posting_number", "status", "created_at", "products": [{"sku", "offer_id", "quantity", "price"}]}`.
  Поля берутся из отправления как есть, типы не меняются. Товар без `price` — `"price": null`.
- В запись не идут: `substatus`, `in_process_at`, `analytics_data`, `financial_data`, `cancellation`,
  данные покупателя и всё остальное — иначе каждое перечитывание меняет хеш записи.
- `period_key` — день окна загрузки (МСК), как у сырья.
- Страница сырья — `{"postings": […], "has_next", "cursor"}` на верхнем уровне или в `result`
  (обе формы уже принимает `parsePostingPage` в `internal/ozon/postings.go`).

### Файлы

| Файл | Что меняется |
|---|---|
| `services/ozon-fetcher/internal/facts/orders.go` (новый) | `splitOrders(page []byte) ([]fkhttp.FactRecord, error)`, константы ресурсов и префикса ключа |
| `services/ozon-fetcher/internal/facts/orders_test.go`, `testdata/` (новые) | тесты разбиения |
| `services/ozon-fetcher/internal/facts/facts.go` | `Resources` += оба ресурса; ветка в `Split` |
| `services/ozon-fetcher/internal/ozonstore/migrations/00011_publish_orders_facts.sql` (новый) | постановка загруженных дней в `outbox_batch` (образец — `00010_publish_funnel_facts.sql`) |
| `services/_contracts/source-fact-envelope/v1/README.md`, `CHANGELOG.md` | две строки таблицы `source_key`; v1.7.0 «заказы Ozon, форма не менялась» |
| `services/ozon-fetcher/README.md`, `services/ozon-fetcher/docs/ozon-api.md` | ресурс публикуется; поля `products[]` по найденной форме |
| `site/src/ServiceGateway/Facade/SourceFactsGatewayFacade.php` | `RESOURCES['ozon-fetcher']` += оба ресурса |
| `ARCHITECTURE.md` | список ресурсов канала фактов; `Changelog` |

### Work items

- 3.1 — `stages/stage-3.md`; `make ozon-fetcher-test` до изменений.
- 3.2 — `splitOrders`. Тесты `orders_test.go`: страница с двумя отправлениями → две записи с ключами
  `ozon:orders:<номер>`; изменение `substatus` и `analytics_data` не меняет `payload`; смена `status`
  меняет; отправление без `posting_number` — ошибка; товар без `price` — `null`; форма с `result` и без;
  `{"postings": []}` — ноль записей; страница без массива `postings` — ошибка.
- 3.3 — `Resources`, `Split`, миграция `00011`. Тесты: `Split` для обоих ресурсов; эталонные тесты
  `httpapi` и `planner` проходят без `-update`; миграция применяется на dev-БД (`make ozon-fetcher-migrate`)
  и повторно не создаёт пачек.
- 3.4 — контракт, README, `ozon-api.md`.
- 3.5 — Symfony: `SourceFactsGatewayFacade::RESOURCES`. Тест
  `tests/Integration/MarketplaceRawFacts/PullSourceFactsActionTest` — пачка `ozon.orders.fbo` применяется
  и видна в `periods('ozon.orders.fbo')`.

Stage checks:
- `make ozon-fetcher-test`, `make ozon-fetcher-vet`, `make ozon-fetcher-lint`; `make site-test-unit`.

Приёмка после деплоя (только чтение, `codex-psql-ro`):
- В `sf_period` оба ресурса по 4 кабинетам с 18.10.2026, в `sf_batch` нет карантина по ним.
- `price` заполнена у всех товаров действующих фактов.
- Цена × количество равна `seller_price` × количество начисления не реже чем в 99 % совпавших пар
  «отправление × SKU» (запрос 1 из `stages/stage-0.md` §8, источник заказов — `sf_fact`).
  **Если нет — Stage 4 не начинается, решение о цене возвращается Владельцу.**
- Прирост `sf_fact` за 7 дней (строк, МБ) записан в `stages/stage-3.md`.
- `app:source-facts:health-check` зелёный.

Reviewer focus:
- Стабильность хеша: в записи нет полей, меняющихся без смены статуса.
- Персональные данные покупателя в запись не попадают.
- Сегодняшний день перечитывается каждый час: новая ревизия = полная пачка дня, это ожидаемо.

---

## Stage 4: модуль `MarketplaceOrders`

Risk: HIGH-LOCAL (новый модуль, миграция, cron)
stage_base_commit: записать перед Work item 4.1
Решение: TASK.md №2, 9, 10, 11

Definition of Done:
- Факты заказов Ozon переведены в строки заказов; факты отчёта WB — в продажи с днём заказа.
- Facade отдаёт когорты «канал × день заказа × SKU × размер» только своей компании.
- Перевод идемпотентен: повторный запуск и новая ревизия не удваивают строки.
- Гейт сообщает о непереведённых днях, расхождении контрольных сумм и статусах вне словаря.
- Исключено: контроллеры и экран; заказы WB (вторая очередь); привязка к листингу (делает потребитель).

### Таблицы

**`mord_line`** — строка заказа Ozon.

| Колонка | Тип | Правило |
|---|---|---|
| `company_id`, `channel`, `order_ref`, `line_key` | uuid, varchar(16), varchar(64), varchar(64) | PK; `order_ref` — номер отправления, `line_key` — SKU |
| `connection_ref`, `source`, `period_date` | varchar(64), varchar(16), date | ключ замены дня; `source`: `fbo` / `fbs` |
| `order_date` | date | день `created_at` по МСК; равен `period_date` |
| `marketplace_sku`, `size` | varchar(64), varchar(64) | `size` — `''` |
| `quantity`, `price_minor` | int, `money_amount_minor` | цена до СПП за единицу |
| `status`, `raw_status` | varchar(16), varchar(64) | `ordered` / `delivered` / `cancelled`; исходный статус Ozon |

Индексы `(company_id, order_date)`, `(company_id, channel, connection_ref, source, period_date)`.

**`mord_sale`** — продажа WB с днём заказа.

| Колонка | Тип | Правило |
|---|---|---|
| `company_id`, `channel`, `source_key` | uuid, varchar(16), varchar(255) | PK; `source_key` — ключ факта отчёта |
| `connection_ref`, `period_date` | varchar(64), date | ключ замены дня; `period_date` — день отчёта |
| `order_ref` | varchar(64) | `srid` |
| `order_date` | date | день МСК из `orderDt` |
| `marketplace_sku`, `size` | varchar(64), varchar(64) | `nmId`; `techSize`, пустой → `UNKNOWN` |
| `quantity`, `amount_minor` | int, `money_amount_minor` | `retailPriceWithDisc` × количество |

Индексы `(company_id, order_date)`, `(company_id, channel, connection_ref, period_date)`.

**`mord_day`** — состояние перевода: PK `(company_id, channel, connection_ref, source, period_date)`;
`facts_revision`, `rules_version`, `row_count`, `control_qty`, `control_amount_minor`, `translated_at`.
`source`: `fbo`, `fbs`, `sales`.

### Файлы

| Файл (`site/src/MarketplaceOrders/…`) | Ответственность |
|---|---|
| `Domain/OrderStatus.php` | enum `ORDERED`, `DELIVERED`, `CANCELLED` |
| `Domain/OzonOrderStatusPolicy.php` | статус Ozon → исход; словарь известных статусов |
| `Domain/OrderLine.php`, `Domain/OrderSale.php` | строка заказа; продажа с днём заказа |
| `Domain/OzonOrderTranslator.php` | факт отправления → строки заказа |
| `Domain/WbSaleTranslator.php` | факт строки отчёта → продажа или ничего |
| `Infrastructure/Query/OrdersStore.php` | состояния дней, замена дня строк и продаж, сверка контрольных сумм |
| `Infrastructure/Query/OrderCohortQuery.php` | когорты и покрытие |
| `Command/TranslateOrdersCommand.php` | `app:marketplace-orders:translate` |
| `Command/OrdersHealthCheckCommand.php` | `app:marketplace-orders:health-check` |
| `Entity/OrderLineRow.php`, `OrderSaleRow.php`, `OrderDay.php` | схема таблиц (только чтение, как `MarketplaceFunnel/Entity`) |
| `Application/DTO/OrderCohortRow.php`, `OrdersCoverage.php` | типы контракта Facade |
| `Facade/MarketplaceOrdersFacadeInterface.php`, `MarketplaceOrdersFacade.php` | вход для других модулей |
| `site/migrations/Version<дата>.php` | три таблицы |

### Интерфейсы

```php
// Domain
OzonOrderStatusPolicy::map(string $rawStatus): OrderStatus
OzonOrderStatusPolicy::isKnown(string $rawStatus): bool
OzonOrderTranslator::translate(array $payload, string $periodDate): array    // list<OrderLine>
//   константы: RESOURCE_FBO = 'ozon.orders.fbo', RESOURCE_FBS = 'ozon.orders.fbs', CHANNEL = 'ozon', RULES_VERSION = '1'
WbSaleTranslator::translate(string $sourceKey, array $payload): ?OrderSale
//   константы: RESOURCE = 'wb.finance.sales-report.daily', CHANNEL = 'wildberries', RULES_VERSION = '1'

// Infrastructure
OrdersStore::dayStates(): array                                               // ключ дня → ['revision', 'rules']
OrdersStore::replaceLinesDay(string $companyId, string $connectionRef, string $source, string $date,
                             int $revision, array $lines /* list<OrderLine> */): void
OrdersStore::replaceSalesDay(string $companyId, string $connectionRef, string $date,
                             int $revision, array $sales /* list<OrderSale> */): void
OrdersStore::mismatchedDays(): array
OrdersStore::unknownStatuses(): array                                         // статус → число строк
OrdersStore::dayKey(string $companyId, string $channel, string $connectionRef, string $date, string $source): string

// Facade — только чтение, транзакций не открывает
MarketplaceOrdersFacadeInterface::cohortRows(string $companyId, \DateTimeImmutable $from,
                                             \DateTimeImmutable $to, ?string $channel = null): array   // list<OrderCohortRow>
MarketplaceOrdersFacadeInterface::coverage(string $companyId): array                                   // list<OrdersCoverage>

// OrderCohortRow: channel, orderDate ('Y-m-d'), marketplaceSku, size, soldQty, soldAmountMinor,
//                 ?orderedQty, ?orderedAmountMinor, ?cancelledQty, ?inTransitQty   (у WB — null)
// OrdersCoverage: channel, firstDate, lastDate, lastTranslatedAt
```

### Правила, которые сигнатуры не задают

- **Статусы Ozon.** `delivered` → `DELIVERED`; `cancelled`, `cancelled_from_split_pending`, `returning`,
  `returned` → `CANCELLED`; всё остальное → `ORDERED`. Словарь известных — тот же, что в
  `Ingestion/Domain/Service/IngestOrderStatusMapper::mapOzon()` (прочитать, не импортировать). Статус
  вне словаря — `ORDERED` и попадает в `unknownStatuses()`.
- **День отправления.** `created_at` → Europe/Moscow → дата. Отправление, чей день не равен `periodDate`,
  не переводится (оно придёт в своём дне) — так отправление на границе суток живёт в одном дне.
- **Товары отправления.** Одна строка на SKU; повтор SKU в отправлении — количества складываются.
  Товар без `sku`, с количеством ≤ 0 или с `price: null` — исключение: день не переводится и виден гейту.
- **Продажа WB.** Строка — продажа, если `docTypeName` без регистра и пробелов равен «продажа» и
  `retailPriceWithDisc` × `quantity` ≠ 0 — то же правило, что в `MarketplaceWb/Domain/SalesReportTranslator`.
  Иначе `null`. Возврат и остальные строки в MVP не переводятся.
- **День заказа WB.** `orderDt` — UTC (замер: на 2 282 заказах разница с московским временем ровно −3 ч):
  разобрать как UTC → Europe/Moscow → дата. Строка продажи без `nmId`, `srid` или с неразбираемым
  `orderDt` — исключение. День продажи (`saleDt`) не хранится: экрану не нужен, его пояс не замерен.
- **Замена дня.** Одна транзакция на день: `pg_advisory_xact_lock(hashtextextended('mord:' || dayKey, 0))`
  → `DELETE` по ключу дня → `INSERT` порциями по 500 → upsert `mord_day` (образец —
  `MarketplaceFunnel/Infrastructure/Query/FunnelStore::replaceDay`).
- **Перевод.** `TranslateOrdersCommand`: `LockableTrait`, опция `--limit` (дней на ресурс, по умолчанию
  500); день переводится, если его нет в `mord_day`, изменилась ревизия фактов или `RULES_VERSION`.
  Сбой дня не останавливает остальные; в конце — `error` со списком и код 1.
- **Когорты.** Ozon: по `mord_line`, группа `(channel, order_date, marketplace_sku, size)`:
  заказано = Σ количество; продано = Σ количество со статусом `delivered`; сумма продаж = Σ количество ×
  цена у `delivered`; отменено и в пути — по статусам. WB: по `mord_sale`, та же группа: продано =
  Σ количество, сумма = Σ `amount_minor`; остальные поля `null`.
- **Cron** (`docker/cron/app.cron`): перевод `11-59/15` (после `app:source-facts:pull` и переводчиков
  денег); гейт — раз в сутки в свободную минуту после 09:43. Гейт описать в `docs/workflow/health-gates.md`.

### Work items

- 4.1 — `stages/stage-4.md`; каркас модуля, `doctrine.yaml`, phpat-правило
  `test_marketplace_orders_reads_raw_facts_only`, `MODULES_WITH_FACADE` += `MarketplaceOrders`.
- 4.2 — `OrderStatus`, `OzonOrderStatusPolicy`. Тест `tests/Unit/MarketplaceOrders/
  OzonOrderStatusPolicyTest`: каждый статус словаря → ожидаемый исход; неизвестный → `ORDERED` и
  `isKnown() === false`; пустая строка → `ORDERED`, не известен.
- 4.3 — `OzonOrderTranslator`. Тест `OzonOrderTranslatorTest`: два товара → две строки; количество 3 и
  цена 1 500,00 → `quantity 3`, `price_minor 150000`; `created_at` 21:30 UTC → следующий день МСК;
  отправление чужого дня → пусто; повтор SKU → одна строка с суммой количеств; `price: null` → исключение.
- 4.4 — `WbSaleTranslator`. Тест `WbSaleTranslatorTest`: «Продажа» с ценой → продажа, сумма = цена ×
  количество; `orderDt` `2026-11-10T22:30:00Z` → день заказа 11.11.2026; «Возврат» → `null`; «Продажа»
  с нулевой выручкой (возмещение ПВЗ) → `null`; «Доставка» → `null`; пустой `techSize` → `UNKNOWN`;
  продажа без `srid` → исключение.
- 4.5 — сущности, миграция, `OrdersStore`. Тест `tests/Integration/MarketplaceOrders/OrdersStoreTest`:
  замена дня удаляет прежние строки только этого дня; контрольные суммы `mord_day` равны строкам;
  `mismatchedDays()` находит день с испорченной строкой.
- 4.6 — `TranslateOrdersCommand`. Тест `TranslateOrdersCommandTest` (факты — подменой
  `MarketplaceRawFactsFacadeInterface`, как в `TranslateFunnelCommandTest`): первая ревизия переведена;
  повторный запуск — ноль
  дней; новая ревизия заменяет день; отправление на границе суток — ровно в одном дне; сбой одного дня
  не мешает другим и даёт код 1; `--limit 1` переводит один день на ресурс.
- 4.7 — `OrderCohortQuery`, Facade. Тест `MarketplaceOrdersFacadeTest`: когорта другой компании не
  возвращается; у Ozon `inTransitQty = ordered − sold − cancelled`; у WB поля заказов `null`; период
  включает обе границы; фильтр по каналу.
- 4.8 — `OrdersHealthCheckCommand`, cron, `health-gates.md`. Тест: чисто → 0; непереведённый день,
  расхождение сумм, статус вне словаря → 1 и `error` в логе.
- 4.9 — `ARCHITECTURE.md`: строка модуля, раздел с уставом, таблицами, Facade (кто коммитит — никто,
  только чтение), `Changelog`.

Stage checks:
- `make site-test-unit`; интеграционные тесты `MarketplaceOrders`; PHPStan по каталогам модуля и его тестов.

Приёмка после деплоя (только чтение):
- `mord_day` покрывает все дни `sf_period` трёх ресурсов; гейт зелёный две ночи подряд.
- Не меньше 98 % отправлений `delivered` за закрытый месяц имеют начисление продажи (по номеру отправления).
- Число строк `mord_sale` с `period_date` в октябре равно числу продаж WB в каноне за октябрь
  (замер 30.11.2026 по фактам — 799 и 799).
- Расхождение заказов дня Ozon с воронкой `mfn_row.orders` на закрытых днях замерено и записано;
  больше 5 % — причина разобрана до закрытия Stage.

Reviewer focus:
- Область компании в `OrderCohortQuery`; интерфейс Facade возвращает DTO и скаляры.
- Часовой пояс: день заказа — МСК у обоих маркетплейсов.
- Первая загрузка: до 315 периодов отчёта WB (105 дней × 3 кабинета) и 176 периодов на каждый ресурс
  заказов Ozon (44 дня × 4 кабинета) укладываются в `--limit 500` и в память команды.

---

## Stage 5: вкладка «РнП»

Risk: MEDIUM (отчёт на существующих образцах, новых таблиц нет)
stage_base_commit: записать перед Work item 5.1
Решение: TASK.md №2, 3, 11, 12. Перед началом — `CLAUDE.frontend.md`, `docs/workflow/twig-conventions.md`.

Definition of Done:
- Вкладка «РнП» показывает план и факт продаж по дню заказа в двух видах: «Динамика» (строки — дни,
  недели или месяцы) и «Товары» (строки — листинги за период).
- Итог «Факт» равен сумме `cohortRows()` за период; итог «План» — сумме ячеек плана.
- Свежие периоды помечены «дозревает»; по Ozon показаны заказано, в пути, отменено.
- Экспорт в xlsx повторяет экран.
- Исключено: прогноз месяца, графики, правка плана с этой вкладки.

### Колонки

| Группа | Колонки |
|---|---|
| Продажи, шт | план, факт, отклонение, % выполнения |
| Продажи, ₽ до СПП | план, факт, отклонение, % выполнения |
| Средний чек | план, факт |
| Валовая прибыль | план, факт, отклонение |
| Справочно (Ozon) | заказано шт, в пути шт, отменено шт |

Над таблицей: «План к дате» и «Факт к дате» за дни по вчера включительно, число дозревающих дней периода.

### Файлы

| Файл (`site/src/MarketplaceSalesPlan/…`) | Ответственность |
|---|---|
| `Domain/PlanFactCell.php` | план и факт одной клетки; формулы TASK.md §5 |
| `Domain/CohortMaturity.php` | дозревает ли день или период |
| `Domain/ListingMatcher.php` | SKU и размер → листинг |
| `Application/DTO/SalesPlanFactFilter.php`, `SalesPlanFactReport.php`, `SalesPlanFactRow.php` | фильтр; отчёт; строка |
| `Application/Service/SalesPlanFactBuilder.php` | сборка отчёта из плана и когорт |
| `Infrastructure/Export/SalesPlanFactXlsxExporter.php` | выгрузка отчёта |
| `Controller/SalesPlanReportController.php` | заглушка Stage 2 заменяется отчётом; `?format=xlsx` |
| `site/templates/marketplace_sales_plan/report.html.twig`, `_report_toolbar.html.twig`, `_report_table.html.twig` | страница, фильтр, таблица |

### Интерфейсы

```php
// Domain
PlanFactCell::__construct(int $planQty, int $planAmountMinor, int $planCostMinor,
                          int $factQty, int $factAmountMinor, int $factCostMinor,
                          ?int $orderedQty = null, ?int $inTransitQty = null, ?int $cancelledQty = null)
PlanFactCell::merge(self $other): self
PlanFactCell::qtyDeviation(): int            // так же amountDeviation(), grossProfitDeviation()
PlanFactCell::qtyCompletion(): ?string       // decimal-строка процента, null при плане 0; так же amountCompletion()
PlanFactCell::planAverageCheck(): ?int       // копейки, null при 0 шт; так же factAverageCheck()
PlanFactCell::planGrossProfit(): int         // так же factGrossProfit()
CohortMaturity::isOpen(\DateTimeImmutable $periodEnd, \DateTimeImmutable $today): bool   // CLOSE_DAYS = 30
ListingMatcher::match(array $found /* list<array{id, size}> */, string $size): ?string

// Application
SalesPlanFactBuilder::build(string $companyId, SalesPlanFactFilter $filter): SalesPlanFactReport
// SalesPlanFactFilter: from, to, step (day|week|month), view (dynamics|listings), ?channel, search, tagIds
//   MAX_DAYS = 366; week — ISO, понедельник–воскресенье
```

### Правила, которые сигнатуры не задают

- **Сборка.** План — `SalesPlanQuery`. Факт — `MarketplaceOrdersFacadeInterface::cohortRows()`. Листинг
  строки факта — `MarketplaceFacade::findListingsByMarketplaceSkus($companyId, $channel, $skus)` +
  `ListingMatcher`.
- **`ListingMatcher`.** Размер пустой (Ozon) — первый листинг SKU. Иначе листинг с тем же размером после
  нормализации (верхний регистр, кириллические двойники → латиница — как
  `TranslateWbDayAction::normalizeSize`); не найден и у карточки один листинг — он; иначе `null`.
- **Себестоимость факта.** Продано шт × цена листинга на день заказа:
  `MarketplaceFacade::getCostPricesForListingsOnDate()` — один вызов на каждый день периода с продажами.
  Листинг без цены — себестоимость 0, строка помечена «нет себестоимости».
  `ponytail:` до 366 запросов на отчёт за год; если замер покажет медленно — запрос цен диапазоном дат.
- **Строки.** «Вне плана» — листинги с фактом без плана в периоде (в виде «Товары» — обычные строки с
  пометкой; в «Динамике» входят в итог). «Без листинга» — факт, чей SKU или размер не найден: одна
  строка на канал. Итог = сумма всех строк, включая обе.
- **Фильтры.** Маркетплейс, поиск по названию и артикулу, теги (`ListingTagFacade::listingIdsByTags`)
  применяются и к плану, и к факту; «Без листинга» при фильтре по тегам или поиску не показывается.
- **Период.** По умолчанию — текущий месяц целиком. Пресеты — `partials/_period_presets.html.twig`.
  Больше 366 дней — ошибка фильтра на странице.
- **Покрытие факта.** `MarketplaceOrdersFacadeInterface::coverage()` даёт первую дату факта канала. Если
  период начинается раньше — над таблицей предупреждение («Факт Ozon есть с 18.10.2026»), а строки
  раньше этой даты не подсвечиваются как провал.
- **Процент.** Decimal-строка с одним знаком; план 0 — «—». Подсветка провала (< 90 %) — только у
  закрытых периодов; у дозревающих — пометка «дозревает» без цвета.
- **Вид «Товары».** Постранично по 50 (Pagerfanta), сортировка по любой числовой колонке.

### Work items

- 5.1 — `stages/stage-5.md`; `PlanFactCell`, `CohortMaturity`. Тесты `tests/Unit/MarketplaceSalesPlan/
  PlanFactCellTest`: план 10, факт 7 → отклонение −3, выполнение `70.0`; план 0, факт 5 → выполнение
  `null`, отклонение 5; 0 шт → средний чек `null`; `merge` складывает все поля, `null` + число = число;
  валовая прибыль = сумма − себестоимость. `CohortMaturityTest`: день 30 дней назад — открыт, 31 — закрыт.
- 5.2 — `ListingMatcher`. Тест: размер `М` (кириллица) находит листинг `M`; один листинг без совпадения
  размера — он; два листинга без совпадения — `null`; пустой список — `null`.
- 5.3 — `SalesPlanFactBuilder`. Тест `tests/Integration/MarketplaceSalesPlan/SalesPlanFactBuilderTest`
  (когорты — подменой `MarketplaceOrdersFacadeInterface`): неделя на стыке месяцев равна сумме своих
  дней; месяц равен сумме дней; листинг с фактом без плана — «Вне плана»; SKU без листинга — «Без
  листинга»; итог равен сумме строк и сумме когорт; фильтр по каналу и по тегу сужает и план, и факт;
  себестоимость факта = продано × цена на день заказа; период 367 дней — ошибка фильтра.
- 5.4 — контроллер, шаблоны. Тест `tests/Functional/MarketplaceSalesPlan/SalesPlanReportPageTest`:
  страница открывается с планом и без; чужая компания не видна; оба вида и три шага отдают 200;
  дозревающий день помечен; период раньше покрытия факта — предупреждение на странице; неверная дата в
  запросе — сообщение, не 500.
- 5.5 — `SalesPlanFactXlsxExporter`. Тест: файл содержит те же строки и итог, что отчёт; числа — числами,
  тексты — текстом.
- 5.6 — `ARCHITECTURE.md`: экран, формулы, `Changelog`; замер времени отчёта.

Stage checks:
- Тесты `MarketplaceSalesPlan`; `make site-cs-twig`, `make site-cs-check`; PHPStan по каталогам модуля.
- Локальная визуальная проверка: месяц по дням, квартал по неделям, пустой факт.

Приёмка после деплоя:
- Итог «Факт» на экране за закрытый месяц по одной компании равен сумме `mord_sale` и строк `delivered`
  из `mord_line` этой компании по `order_date` за тот же месяц (запрос на чтение).
- Доля факта в строке «Без листинга» за ноябрь замерена и записана; больше 1 % — причина разобрана.
- Отчёт за месяц по компании с 950 листингами открывается быстрее 3 секунд; замер записан.
- Проверка Владельцем: один товар, один день заказа — продано и сумма совпадают с кабинетом.

Reviewer focus:
- Деление на ноль и `null` в `PlanFactCell`.
- Итог экрана равен сумме Facade — ни одна строка факта не теряется при сопоставлении с листингом.
- Дозревающие периоды не окрашены как провал.
- Видимые сообщения об ошибках фильтра.

---

## Случаи, которые задача не называет

Встретятся первыми в живых данных. За каждым закреплён тест выше.

| № | Случай | Ожидаемое поведение | Тест |
|---|---|---|---|
| 1 | Отправление на границе суток пришло в двух днях | в `mord_line` одно, в своём дне МСК | 4.3, 4.6 |
| 2 | Несколько товаров и количество больше 1 | сумма по каждой строке: цена × количество | 4.3 |
| 3 | Нулевой план или нулевой факт | «—» вместо процента и среднего чека | 5.1 |
| 4 | Факт без плана и факт без листинга | видны отдельными строками, входят в итог | 5.3 |
| 5 | Повтор пачки, файла, перевода дня | число строк не меняется | 1.4, 1.6, 4.6 |
| 6 | Новый статус Ozon вне словаря | заказ «в пути», статус виден гейту | 4.2, 4.8 |
| 7 | Заказ WB ночью по Москве | попадает в день МСК, а не UTC | 4.4 |

## Порядок и остановки

1. Stage 1 → Stage 2 → PR A → «run the migration and deploy».
2. Stage 3 → PR B → «merge and deploy» → приёмка цены. Может идти параллельно с PR A.
3. Stage 4 → PR C → «run the migration and deploy» → две ночи гейта.
4. Stage 5 → PR D → «merge and deploy» → приёмка Владельцем.

Остановка с вопросом Владельцу — только если приёмка цены Stage 3 не прошла (меньше 99 %) или в первых
фактах нет поля `price`.

# ARCHITECTURE.md — VashFinDir

> **Живой документ: только текущее состояние контрактов.** Обновляется в том же PR, что и модуль или публичный контракт.
> История изменений — одной строкой в `docs/architecture/changelog.md` (новые сверху), в разделы её не писать.
> Читается: Claude Code и Codex (по `AGENTS.md`), Claude.ai Projects (через Knowledge).
> **Целиком не читать.** Карта файла: `grep -n '^## ' ARCHITECTURE.md`. Сквозные темы (Shared, безопасность, Messenger, Cron, конфигурация, ADR) — разделы до модулей; контракты модуля — раздел `## Модуль <Имя>`.
> Facade-методы, Enum и поля Entity брать отсюда и из кода, не выдумывать. Новый метод, Enum или Entity, однозначно следующий из задачи, — создать и описать здесь в том же Stage (`CLAUDE.md`, «Перед кодом»).

## Модули (`src/`)

| Модуль | Назначение | companyId паттерн |
|---|---|---|
| `Cash` | Денежные счета, транзакции, импорт выписок (файл, 1С, контракт для банков), план платежей | `Company $company` (legacy) |
| `Mcp` | Внешний пользовательский MCP, согласия OAuth и инструменты ДДС через CashFacade | `string $companyId` |
| `BankSync` | Подключения к API банков (Альфа), загрузка выписки в ДДС через `CashFacade` | `string $companyId` ✅ |
| `Marketplace` | **Легаси с 13.11.2026**, кроме листингов, себестоимости по датам и подключений. WB/Ozon: продажи, возвраты, расходы, закрытие месяца. Развивается только работа с листингами (`MarketplaceListing`, баркоды, теги, связка с товаром), себестоимость по датам (`MarketplaceInventoryCostPrice`) и подключения (`MarketplaceConnection`, страница «Подключения») | смешанный |
| `Catalog` | Товары, штрихкоды, закупочные цены | смешанный (`Product` ещё на `Company $company`) |
| `Deals` | Сделки | `Company $company` (legacy) |
| `Finance` | PnL-отчёты, кэшфлоу, фасады финансовой аналитики | `Company $company` (legacy) |
| `Payroll` | Сотрудники и ежемесячные начисления с проведением в ОПиУ | `string $companyId` |
| `Company` | Компании, пользователи, приглашения, тарифы | — (владелец) |
| `Balance` | Автономный управленческий баланс, счета и журнал движений | `string $companyId` ✅ |
| `Billing` | Тарифы, подписка компании, журнал оплат (`docs/tasks/billing`) | `string $companyId` ✅ |
| `Budget` | Бюджет ОПиУ: варианты на год и плановые суммы (`docs/tasks/pl-budget`) | `string $companyId` ✅ |
| `Loan` | Кредиты и займы | legacy |
| `Telegram` | Telegram-бот, вебхуки | — |
| `MoySklad` | Интеграция с МойСклад | `string $companyId` ✅ |
| `OneC` | Универсальные банковские выписки 2.0, счета покупателей БП 3.0 | `string $companyId` ✅ |
| `Api` | Внешние Bearer-ключи API компании и подготовленные права (api-management) | `string $companyId` ✅ |
| `Settlement` | Ядро взаиморасчётов с контрагентами: основания расчётов, распределения, погашения | `string $companyId` ✅ |
| `Analytics` | Аналитические запросы и дашборды | — |
| `MarketplaceAnalytics` | Аналитика маркетплейсов (витрина) | — |
| `MarketplaceAds` | **Легаси с 13.11.2026.** Рекламные отчёты WB/Ozon: загрузка raw → распределение затрат | `string $companyId` ✅ |
| `Inventory` | Загрузка raw-остатков маркетплейсов, нормализация в StockSnapshot, UI-отчёт остатков | `string $companyId` ✅ |
| `Ingestion` | **Легаси с 13.11.2026.** Каркас ingestion-пайплайнов, credential seam и unified raw-слой | `string $companyId` + Doctrine `company` filter ✅ |
| `Notification` | Каналы уведомлений (email и др.) | — |
| `Shared` | Общий код: ActiveCompanyService, аудит, безопасность, storage | — |
| `Admin` | Административная панель (отдельный firewall) | — |
| `Report` | Построители отчётов (ДДС cashflow) | — |
| `ServiceGateway` | Шлюз к сервисам `services/`: клиенты, витрины их данных (`docs/architecture/service-gateway.md`) | — (данные сервисов без компаний) |
| `MarketplaceRawFacts` | Новый контур маркетплейсов: сырые факты маркетплейсов от сервисов (`ozon-fetcher`, `wb-fetcher`) — хранит как есть, без разбора; таблицы `sf_*` | `string $companyId` ✅ |
| `MarketplaceOzon` | Новый контур: переводчик фактов Ozon в канон, справочник типов источника, карантин | `string $companyId` ✅ (справочник типов — общий) |
| `MarketplaceWb` | Новый контур: переводчик фактов WB в канон, справочник типов источника, карантин | `string $companyId` ✅ (справочник типов — общий) |
| `MarketplaceOperations` | Новый контур: канон операций маркетплейсов (вид операции → уровень каскада), не знает каналов | `string $companyId` ✅ |
| `MarketplaceEconomics` | Новый контур: витрина экономики SKU из канона, недельный отчёт | `string $companyId` ✅ |
| `MarketplacePlProjection` | Новый контур: проекция канона в статьи ОПиУ по правилам и шаблону | `string $companyId` ✅ |
| `MarketplaceFunnel` | Воронка продаж Ozon/WB из фактов `MarketplaceRawFacts`; в экономику и ОПиУ не подмешивается | `string $companyId` ✅ |
| `MarketplaceQuality` | Экран качества данных нового контура: сводит звенья только через их фасады, своих таблиц нет | — |
| `MarketplaceSalesPlan` | План продаж «листинг × день» и экран План-Факт (РнП); листинги, теги и себестоимость — через `Marketplace\Facade` | `string $companyId` ✅ |
| `MarketplaceOrders` | Заказы Ozon и продажи WB по дню заказа из фактов `MarketplaceRawFacts`; когорты для План-Факта — `MarketplaceOrdersFacadeInterface` | `string $companyId` ✅ |

**Legacy-зона** (пуста после миграции, новый код туда НЕ идёт):
`src/Entity/` · `src/Service/` · `src/Repository/` · `src/Controller/`

Сущностей здесь больше нет — каталоги пусты (только `.gitignore`). Переехали:
`Document`, `DocumentOperation`, `PLCategory`, `PLDailyTotal`, `PLMonthlySnapshot` → `Finance/Entity/`;
`ProjectDirection`, `Counterparty`, `ReportApiKey` → `Company/Entity/`.

Каталоги оставлены как guard-путь: класть сюда новые Entity/Service/Repository/Controller всё равно запрещено — используй `src/{Module}/`.

## Entity — статус миграции на `string $companyId`

| Entity | Модуль | Паттерн |
|---|---|---|
| `MoySkladConnection` | MoySklad | `string $companyId` ✅ |
| `MarketplaceMonthClose` | Marketplace | `string $companyId` ✅ |
| `MarketplaceOzonRealization` | Marketplace | `string $companyId` ✅ |
| `MarketplaceJobLog` | Marketplace | `string $companyId` ✅ |
| `MarketplaceCostPLMapping` | Marketplace | `string $companyId` ✅ |
| `MarketplaceAdvertisingCost` | Marketplace | `string $companyId` ✅ |
| `MarketplaceOrder` | Marketplace | `string $companyId` ✅ |
| `OzonTransactionTotalsCheck` | Marketplace | `string $companyId` ✅ |
| `OzonReconciliationRun` | Marketplace | `string $companyId` ✅ |
| `OzonReconciliationLine` | Marketplace | `string $companyId` ✅ |
| `MarketplaceFinancialReportSyncStatus` | Marketplace | `string $companyId` ✅ |
| `MarketplaceFinancialReportSyncError` | Marketplace | `string $companyId` ✅ |
| `MarketplaceListingTag` | Marketplace | `string $companyId` ✅ |
| `UnitEconomyCostMapping` | MarketplaceAnalytics | `string $companyId` ✅ |
| `ListingDailySnapshot` | MarketplaceAnalytics | `string $companyId` ✅ |
| `AdRawDocument` | MarketplaceAds | `string $companyId` ✅ |
| `AdDocument` | MarketplaceAds | `string $companyId` ✅ |
| `AdDocumentLine` | MarketplaceAds | своего поля нет — компания через `AdDocument` |
| `AdLoadJob` | MarketplaceAds | `string $companyId` ✅ |
| `AdChunkProgress` | MarketplaceAds | через `jobId` (IDOR через AdLoadJob) |
| `OzonAdPendingReport` | MarketplaceAds | `string $companyId` ✅ |
| `AdScheduledBatch` | MarketplaceAds | `string $companyId` ✅ |
| `InventorySnapshotSession` | Inventory | `string $companyId` ✅ |
| `InventoryRawSnapshot` | Inventory | `string $companyId` ✅ |
| `Location` | Inventory | `string $companyId` ✅ |
| `StockSnapshot` | Inventory | `string $companyId` ✅ |
| `IngestionTenantProbe` | Ingestion | `string $companyId` + Doctrine `company` filter ✅ |
| `IngestionCredential` | Ingestion | `string $companyId` + Doctrine `company` filter ✅ |
| `IngestRawRecord` | Ingestion | `string $companyId` + Doctrine `company` filter ✅ |
| `IngestCursor` | Ingestion | `string $companyId` + Doctrine `company` filter ✅ |
| `SyncJob` | Ingestion | `string $companyId` + Doctrine `company` filter ✅ |
| `FinancialTransaction` | Ingestion | `string $companyId` + Doctrine `company` filter ✅ |
| `SystemCounterparty` | Ingestion | global dictionary, no company filter |
| `ExternalCategory` | Ingestion | global marketplace source dictionary, no company filter |
| `ExternalCategoryMapping` | Ingestion | global mapping dictionary, no company filter |
| `NormalizationIssue` | Ingestion | `string $companyId` + Doctrine `company` filter ✅ |
| `IngestOrder` | Ingestion | `string $companyId` + Doctrine `company` filter ✅ |
| `IngestOrderItem` | Ingestion | `string $companyId` + Doctrine `company` filter ✅ |
| `IngestOrderStatusEvent` | Ingestion | `string $companyId` + Doctrine `company` filter ✅ |
| `Product` | Catalog | `Company $company` (legacy) — ещё не мигрирован |
| `ProductImport` | Catalog | `string $companyId` ✅ |
| `ProductBarcode` | Catalog | `string $companyId` ✅ |
| `ProductPurchasePrice` | Catalog | `string $companyId` ✅ |
| `AuditLog` | Shared | `string $companyId` ✅ |
| `FinancialResponsibilityCenter` | Company | `string $companyId` ✅ |
| `FinancialResponsibilityCenterProject` | Company | `string $companyId` + same-company pair guard ✅ |
| `CashTransactionSplit` | Cash | `string $companyId` ✅ |
| `CashTransaction`, `MoneyAccount` и др. | Cash | `Company $company` (legacy) |
| `Deal`, `ChargeType` | Deals | `Company $company` (legacy) |
| `PLCategory`, `Document`, `PLDailyTotal`, `PLMonthlySnapshot` | Finance | `Company $company` (legacy) |
| `DocumentOperation` | Finance | своего поля нет — компания через `Document` |
| `ProjectDirection`, `Counterparty`, `ReportApiKey` | Company | `Company $company` (legacy) |
| `CompanyRole` | Company | `?Company $company` — `NULL` = системный шаблон (общий для всех компаний) |

## Shared-сервисы (доступны во всех модулях)

```php
// Текущая компания из сессии — обязателен в каждом контроллере. Недоступную компанию из сессии
// (отозвано членство, компания удаляется) заменяет своей или первой компанией участника.
App\Shared\Service\ActiveCompanyService::getActiveCompany(): Company
// Снимает одноразовую метку сессии «недоступную компанию заменили на $activeCompanyId» (уведомление legacy-shell)
App\Shared\Service\ActiveCompanyService::consumeReplacedNotice(string $activeCompanyId): bool
// Та же метка без снятия: о замене ещё не сказали, запись отклоняет StalePageWriteSubscriber (модуль Company)
App\Shared\Service\ActiveCompanyService::isReplacedNoticePending(string $activeCompanyId): bool

// Структурированное логирование (каналы: import.bank1c, recalc, deprecation)
App\Shared\Service\AppLogger

// Диагностические замеры этапов (Marketplace M1), no-op при выключенном флаге
App\Shared\Infrastructure\Performance\PerformanceRecorder

// Шифрование sensitive-полей (токены, ключи API)
App\Shared\Security\Service\SodiumFieldEncryptionService

// Перешифровка значения активной версией ключа (с проверкой расшифровкой)
App\Shared\Security\Service\SecretRotationService

// Ротатор секретов модуля для app:security:rotate-keys (тег app.security.secret_rotator)
App\Shared\Security\Contract\SecretRotatorInterface
```

### `src/Shared/Enum/AuditLogAction.php`

```php
enum AuditLogAction: string
{
    case CREATE = 'CREATE';
    case UPDATE = 'UPDATE';
    case SOFT_DELETE = 'SOFT_DELETE';
    case DELETE = 'DELETE';
    case RESTORE = 'RESTORE';
}
```

### `src/Shared/Domain/AbcClass.php`

```php
enum AbcClass: string
{
    case A = 'A'; // накопленная доля до листинга < 80%
    case B = 'B'; // < 95%
    case C = 'C'; // остальные; для выручки — и значение ≤ 0
    case D = 'D'; // убыток: прибыль ≤ 0 (только ABC по прибыли)
}
```
Классы обоих отчётов считает `Shared\Domain\AbcClassificationPolicy` (в копейках, равные значения — по ID).
`UnitExtendedQuery` отдаёт `abcRevenue` (база — выручка − возвраты) и `abcProfit` по всему
набору периода/маркетплейса/тегов — до поиска и лимита строк.
Без фильтра по тегам `UnitExtendedQuery` отдаёт `unallocated` — затраты без листинга
(комиссия/логистика/прочие по `resolveUnitBucket`, `profit = −totalCosts`, разбивка), и
они входят в `totals`; под фильтром тегов и без таких затрат — `null`. Реклама в
`totals.adSpend` — по статистике (паритет с efficiency); листинг только с рекламой —
строка с убытком (висячий `listing_id` статистики — только в `totals`). Учётные рекламные
категории (`AdStatisticsCostCategories::codes()`) не входят ни в строки, ни в `unallocated`.
Карточки (`WidgetSummaryQuery`) = «Итого» в P&L-знаке, с тегами и без: группы
`Комиссия`/`Логистика`/`Реклама`/`Прочие` по `resolveUnitBucket`, реклама — та же
статистика, `adAccrued` — учёт рекламы справкой (`null` под тегами). Сходимость —
`UnitExtendedUnallocatedRowTest`.
Прибыль (строки, «Итого», свод по тегам, карточки, ABC) — после НДС: `revenueWithSpp` (продажи − возвраты по цене
с СПП) и `vat` даёт `MarketplaceFacade::getRevenueWithSppByListing()` (`ListingRevenueWithSppDTO`; Ozon —
`raw_data.commission.sale_price`, WB — `total_revenue` продажи и `retailAmount` возврата; округление НДС по
листингу × дню), ставки — `VatRatesByMonth`. Операция без цены с СПП (Ozon v3) в базу не входит и считается в
`sppMissingRows` / `vatMissingRows` — на экране и в xlsx предупреждение.
Для листингов из `detailListingIds` фасад дополнительно отдаёт `saleDays` — известные цены, себестоимость, количество и базу НДС по дням. При частичном покрытии Unit переносит долю известных сумм пропорционально штукам самовыкупов за тот же день.
`MarketplaceFacade::ozonPartnerDropoffByDay` даёт нетто партнёрского Drop-off в копейках по листингу и дню. В Unit Extended партнёрская обработка и последняя миля остаются в прочих услугах. Логистика самовыкупов показана справочно.

### Shared Value Objects — `Money`

`App\Shared\Domain\ValueObject\Money` — `final readonly`, хранит сумму в минорных единицах
(`int $amountMinor`) и валюту ISO-4217. Вся арифметика — bcmath, без float.

```php
// Создание / конвертация
Money::fromMinor(int $amountMinor, string $currency): self
Money::fromString(string $decimal, string $currency): self   // '1 234,56' -> minor; scale по валюте (Intl)
$money->toDecimalString(): string                            // 12345 (RUB) -> '123.45'

// Арифметика (валюта обязана совпадать → MoneyMismatchException)
$money->add(self): self;  $money->subtract(self): self;  $money->negate(): self
$money->multiply(string $factor, RoundingMode = HALF_UP): self
$money->percentage(string $percent, RoundingMode = HALF_UP): self
$money->multiplyByRatio(string $numerator, string $denominator, RoundingMode = HALF_UP): self
                                                             // × numerator/denominator, одно округление; НДС «из суммы»
$money->abs(): self

// Сравнение / предикаты
$money->compareTo(self): int;  $money->equals(self): bool
$money->isZero(): bool;  $money->isPositive(): bool;  $money->isNegative(): bool
$money->amountMinor(): int;  $money->currency(): string
```

- `App\Shared\Domain\ValueObject\RoundingMode` — enum `HALF_UP` (от нуля) / `HALF_EVEN` (банковское).
- Округление масштаба — по числу знаков валюты (`Intl\Currencies::getFractionDigits`, fallback 2).
- Диапазон: PHP `int` 64-бит ≈ ±9.2·10¹⁶ ₽ (минор). Выход за пределы (в `fromString`,
  `multiply`, `percentage`, `multiplyByRatio`, `abs` при `PHP_INT_MIN`) бросает
  `MoneyOverflowException` — тихого int-wrap нет.
- `multiplyByRatio`: числитель и знаменатель — decimal-строки до 12 знаков после
  точки, знаменатель не ноль; результат точен (верное округление `HALF_UP` и
  `HALF_EVEN`) при |знаменателе| < 10¹². Деления «на произвольное число»
  отдельно нет — только эта операция.

**Doctrine-маппинг (Embeddable):** `Money` помечен `#[ORM\Embeddable]` и встраивается в Entity
через `#[ORM\Embedded(class: Money::class)]` → две колонки (`*_amount_minor` bigint + `*_currency`).
Сумма мапится кастомным типом `App\Shared\Infrastructure\Doctrine\MoneyAmountType`
(`money_amount_minor`, extends `BigIntType`) — гидрирует bigint в PHP `int`, а не string.
Зарегистрирован в `config/packages/doctrine.yaml > dbal.types`; namespace VO покрыт маппингом
`SharedValueObject`. SQL-агрегация по сумме (`SUM`/`ORDER BY`) работает на отдельной колонке.

**BIGINT со `string`-свойством** мапится типом `bigint_string`
(`App\Shared\Infrastructure\Doctrine\StringBigIntType`, extends `BigIntType`) — гидрирует
строку на любой версии DBAL. Штатный `Types::BIGINT` для `string`-свойства не использовать:
в DBAL 4 он отдаёт `int`, и UnitOfWork видит изменение у каждой загруженной сущности.

**Схема БД: миграции — источник истины.** Прод, CI и тесты создают схему только миграциями.
Маппинг сущностей обязан совпадать с БД после миграций; сверку держит гейт
`tests/Integration/Shared/Doctrine/SchemaInSyncWithMigrationsTest` (CI, integration).

- Объекты, которых нет в атрибутах, модуль описывает в
  `src/{Module}/Infrastructure/Doctrine/{Module}SchemaExtension` (`SchemaExtension`, тег
  `app.doctrine_schema_extension`, применяет `SchemaExtensionListener` на `postGenerateSchema`):
  DBAL-таблицы (`deals_deal_sequence`, `product_import_sequences`,
  `marketplace_listing_tag_assignments`), последовательность `companies_public_id_seq`, внешние
  ключи на строковые ссылки (`string $companyId`), составные ключи `(company_id, …)` Баланса и
  МойСклад, частичные индексы и индексы по выражению, хранение `timestamp(6)` у колонок Ingestion и
  Inventory, объявленных `datetime_immutable`.
- Индекс по выражению описывается так, как его видит интроспекция DBAL: обычные колонки и `WHERE`
  без выражения; `WHERE` — в нормализованном виде `pg_get_expr()` (`((status)::text = 'x'::text)`).
  Так же — в атрибутах сущностей.
- Атрибут повторяет миграцию: `default`, длина, `Types::JSONB` для `jsonb`, имя индекса.
- `doctrine.dbal.schema_manager_factory` → `NormalizingSchemaManagerFactory`: интроспекция
  возвращает `timestamp(3)/(6)` их типы (`datetime_immutable_utc_ms` / `_us`), `now()` — как
  `CurrentTimestamp`, `jsonb` — как тип `jsonb`. Только сравнение схемы; runtime-запросы не затронуты.
- Гейт без исключений: расхождение закрывается миграцией или описанием в маппинге.

## Tagged Services — текущие группы

| Тег | Назначение |
|---|---|
| `app.marketplace.cost_calculator` | Калькуляторы WB-затрат (priority в services.yaml) |
| `marketplace.data_source` | Источники данных для закрытия месяца |
| `app.notification.sender` | Каналы отправки уведомлений |
| `marketplace_ads.raw_data_parser` | Парсеры raw-данных рекламных отчётов (Ozon, WB) |
| `app.security.secret_rotator` | Ротаторы секретов модулей для `app:security:rotate-keys`: `MarketplaceSecretRotator` (`api_key`), `MoySkladSecretRotator` (`access_token`, `refresh_token`), `BankSyncSecretRotator` (`credentials`) |
| `marketplace_ads.platform_client` | API-клиенты рекламных площадок. `OzonAdClient` работает с Ozon Performance API (OAuth2, async-репорты, CSV). `WildberriesAdClient` читает текущие `/adv/v1/upd` и `/adv/v3/fullstats` с точным JSON-number boundary |
| `app.marketplace.raw_processor` | Процессоры сырых документов маркетплейсов (`MarketplaceRawProcessorInterface`, реестр `MarketplaceRawProcessorRegistry`) |
| `marketplace.row_classifier` | Классификаторы строк отчётов (`RowClassifierRegistry`: WB, Ozon by-day) |
| `app.ingestion.connector`, `app.ingestion.mapper`, `app.ingestion.order_mapper`, `app.ingestion.incremental_strategy`, `app.ingestion.listing_resolver` | Расширения Ingestion: коннекторы источников, мапперы, стратегии инкремента, резолверы листингов (`config/services.yaml`) |
| `bank_sync.provider`, `bank_sync.authorization_provider` | Банки модуля BankSync: `BankProviderInterface`, `BankAuthorizationProviderInterface` (атрибут `#[AutoconfigureTag]`) |
| `app.service_gateway.ai_task_result_consumer` | Потребители результатов ИИ-задач в модулях-владельцах (`AiTaskResultConsumerInterface`) |
| `app.service_coverage_client` | Клиенты покрытия сервисов для `ServiceCoverageRefreshCommand` (ozon-fetcher, wb-fetcher) |
| `app.doctrine_schema_extension` | Объекты схемы вне маппинга Doctrine (частичные индексы и т. п.) — `Shared\Infrastructure\Doctrine\Schema\SchemaExtension` |

## Firewall и роли безопасности

```
spa_account → stateful, SPA_ACCOUNT_HOST + /api/account/v1/, отдельный context
spa_admin   → stateful, SPA_ADMIN_HOST + /api/admin/v1/, системный ROLE_ADMIN
main        → form_login для пользователей
admin       → отдельный firewall для /admin
public_api  → stateless, анонимный /api/public/
internal_api → stateless, /internal/* для сервисов services/
```

Legacy-выход из клиентского и административного меню — `POST /logout` (`app_logout`,
firewall `main`), stateless CSRF `logout` с проверкой источника запроса, перенаправление
на `/login`. Сессия завершается целиком, включая контекст `admin`. Корректная форма
работает и при истёкшей сессии. Symfony доверяет X-Forwarded-* от приватных прокси.

### Same-origin account/admin API

`Shared/Security/Spa` использует существующий provider User и password hasher.
`SpaHttpSubscriber` до routing/security запрещает чужой host/prefix, проверяет
Origin (Referer fallback), нормализует JSON и ставит no-store. CSRF purpose
realm+login/logout/company_select; новый transport не делает redirect.
Сессии Redis host-only, отдельные contexts, без SSO/Domain cookie. Admin role
проверяется до выдачи сессии и при последующих запросах; company admin отдельно.

`Company/Application/Query/AccountSessionQuery` возвращает user, active_company
и permissions через текущий ActiveCompanyService/ModuleAccessResolver. Discovery
и `CompanyFacade::listAccessibleCompaniesForUser` используют единый repository
query: owner или ACTIVE membership, без deletionRequestedAt, DISTINCT, name/id.
Выбор компании проверяет userHasAccess и меняет только active_company_id текущей
сессии. Admin session не содержит компанию и отдаёт `access.super_admin`. Экран
пользователей вызывает `/api/admin/v1/users` и методы карточки, смены роли и
создания аккаунта. Смена роли использует общий Action с legacy. Контроллер
`PUT /api/admin/v1/companies/{companyId}/ai-access` находится в ServiceGateway
и использует тот же Action, что legacy. Назначения CSRF — `user_role`,
`ai_access`, `account_create`. Контракты — TASK/API area account;
генерируемые TS-типы — site/packages/api/src/generated/account-schema.d.ts.

### Внутренний API `/internal/*` (сервисы `services/`)

- Firewall `internal_api` (`^/internal/`), `InternalServiceAuthenticator` →
  `InternalAccessPolicy`: `Authorization: Bearer <INTERNAL_AUTH_TOKEN>`
  (`hash_equals`, токен ≥ 32 символов) и IP клиента в `INTERNAL_ALLOWED_IPS`
  (CIDR через запятую, `IpUtils`). Principal — `InternalServicePrincipal`,
  роль `ROLE_INTERNAL_SERVICE`, без пользователя и компании.
- Пустой токен или allowlist — закрыто для всех (fail-closed). В `site/.env`
  значения пустые; прод-значения задаются вместе с выводом сервисов на прод.
- Отказ: `{"error":{"code","message"}}` — 401 `internal_auth_required`,
  403 `internal_ip_forbidden`, 403 `internal_api_disabled`; warning-лог с
  путём, IP и причиной, без токена.
- nginx (`docker/common/nginx/conf.d/default.conf`): `/internal/` с
  `X-Forwarded-For` (пришёл через публичный traefik) → 404. Сервисы ходят в
  `site-nginx` напрямую по docker-сети.
- Контроллеры — `App\{Module}\Controller\Internal\`; модульный гейт их
  пропускает (`ModuleAccessMap::EXEMPT_PREFIXES`), контекст компании не
  используется. `GET /internal/ping` → `{"status":"ok"}`.
- `GET /internal/marketplace-connections?provider=ozon` — снимок активных
  Ozon-кабинетов с ключами по контракту `services/_contracts/marketplace-connections/v1`
  (`MarketplaceConnectionsController` → `ActiveConnectionCredentialsQuery`
  (`@companyScopeExempt`, расшифровка через `ConnectionApiKeyCodec`) →
  `MarketplaceConnectionsSnapshotBuilder`). Кабинет = компания: seller и
  performance одной компании — один элемент; `connection_ref` — id seller,
  без seller — id performance. Ключ, который не расшифровался, — кабинет без
  него, один error-лог на запрос; кабинет без пригодных ключей не выдаётся.
  Ресурсы seller — финансовые всегда (в т. ч. баланс дня `ozon.finance.balance`), отправления (`ozon.orders.fbo`,
  `ozon.orders.fbs`) — только компаниям из параметра `ozon_fetcher.orders_companies`
  (`site/config/services.yaml`; `['*']` — всем, `[]` — никому), начисления по
  отправлениям (`ozon.finance.accrual-postings`) — из них компаниям
  `ozon_fetcher.accrual_postings_companies`, каталог товаров (`ozon.products.list`,
  `ozon.products.info`) — компаниям `ozon_fetcher.products_companies`, снимки остатков
  (`ozon.stocks`) — компаниям `ozon_fetcher.stocks_companies`, снимки цен (`ozon.prices`) и
  остатков по складам (`ozon.stocks.warehouses`, только вместе с `ozon.stocks`) — компаниям
  `ozon_fetcher.snapshots_companies`, поисковая аналитика (`ozon.analytics.queries`,
  `ozon.analytics.queries.details`, только вместе с `ozon.stocks`) — компаниям
  `ozon_fetcher.search_analytics_companies`, воронка продаж (`ozon.analytics.funnel`) — им же без условия
  остатков, возвраты (`ozon.returns`) — компаниям
  `ozon_fetcher.returns_companies`, снимки акций, поставок и кластеров (`ozon.actions`, `ozon.supplies`,
  `ozon.clusters`) — компаниям `ozon_fetcher.reference_companies`; ресурсы
  рекламы performance (`ozon.ads.campaigns`, `ozon.ads.expense`, `ozon.ads.daily`) — компаниям
  `ozon_fetcher.ads_companies`, отчёты по товарам (`ozon.ads.statistics`,
  `ozon.ads.statistics.tail`) и по заказам (`ozon.ads.statistics.orders`) — из них компаниям `ozon_fetcher.ads_reports_companies`.
- `GET /internal/marketplace-connections?provider=wildberries` — снимок активных
  WB-кабинетов для wb-fetcher (тот же контроллер и Query → `WbConnectionsSnapshotBuilder`):
  кабинет = seller-подключение WB, `connection_ref` и `seller.client_id` — id подключения
  (единица лимита отчёта WB, как бакет `connection:<id>` в `WbFinanceRateLimiter`),
  `performance: null`; без пригодного токена не выдаётся. Ресурсы
  `wb.finance.sales-report.daily`, `wb.finance.sales-report.weekly`, `wb.ads.daily`, `wb.analytics.funnel`,
  `wb.analytics.search`, снимок баланса `wb.finance.balance` — компаниям из
  `wb_fetcher.finance_companies` (`['*']` — всем, `[]` — никому), остальным `[]`. На проде `['*']`:
  кабинеты ограничивает allowlist wb-fetcher (`vars.WB_FETCHER_CONNECTION_ALLOWLIST`, `docs/maintenance/wb-fetcher-prod.md`).
  Другие провайдеры — 422 `unsupported_provider`.
- `POST /internal/wb-finance/sales-reports/slot` и `POST /internal/wb-finance/sales-reports/rate-limited`
  (`WbFinanceSalesReportsSlotController`, `WbFinanceSalesReportsRateLimitedController`) — общая с
  wb-fetcher квота WB finance (контракт `services/_contracts/wb-finance-quota/v1`): слот и 429 через
  `WbFinanceThrottleFacade` в бакете `connection:<connection_ref>` — тот же, что у
  `SyncWbFinancialReportDayHandler` и Ingestion. Неверный вход — 422 `invalid_request`.

Иерархия ролей: `ROLE_USER → ROLE_COMPANY_USER → ROLE_COMPANY_OWNER`
Admin-роли: `ROLE_ADMIN → ROLE_SUPER_ADMIN`

Публичное API: токен через `?token=...` (ReportApiKey)
Rate limiting: `reports_api` — 60 req/мин · `registration` — 5 req/10 мин
Login throttling: 5 попыток / 15 мин (`security.yaml`, firewall `main`)

## Модульные роли доступа (`src/Company/Security/`)

Перед доступом к разделам действует дополнительный фильтр кабинета. `CompanyModule` задаёт marketplace, moysklad, onec, deals, loans. `CompanyModules::disabled/replace` читает и меняет только отключения в `company_disabled_modules` под блокировкой компании при записи. Нет строки — модуль включён. `ModuleAccessSubscriber` проверяет модуль дополнительно к роли, включая владельца. МойСклад независим от Маркетплейсов при общей роли. API 1С проверяет компанию токена.

При создании администратором передаётся список включённых `modules`, отсутствие поля включает всё. Изменения через `admin_company_modules` требуют ROLE_ADMIN и CSRF. Синхронный `CompanyModuleChanged` внутри транзакции останавливает действующие подключения МойСклад и маркетплейсов через is_active и paused_by_module. Включение возвращает только приостановленные модулем подключения. Запрос удаления компании сбрасывает признак возобновления.
Запись подключения после проверки ключа через `CompanyModules::writeConnection` повторно проверяет модуль под блокировкой компании. Локальная пересборка предварительного ОПиУ учитывает приостановленные подключения.

Владелец компании раздаёт участникам доступ к группам модулей через **шаблоны ролей**
(`company_role`). Per-member override отсутствует по решению владельца: нестандартный
доступ = копия шаблона. Уровни — `none | read | write`, `write ⊃ read`.

| Класс | Роль |
|---|---|
| `Module` (enum) | 6 групп модулей — единственный источник списка (`self_buyouts` — подраздел «Маркетплейсов» под своим правом) |
| `AccessLevel` (enum) | `none/read/write` + `atLeast()` |
| `ModuleAccess` | Константы атрибутов `module.<group>.read|write` + `parse()` |
| `ModuleAccessMap` | Карта FQCN/namespace-префиксов контроллеров → `Module`; побеждает самый длинный префикс |
| `ModuleAccessVoter` | Голосует по `module.*`, делегирует резолверу |
| `ModuleAccessResolver` | Уровни текущего пользователя; мемоизация на запрос по паре (user, company), `ResetInterface`; `allowsForCompany()` применяет те же правила к явной компании и её членству |
| `ModuleAccessSubscriber` | **Read-гейт fail-closed** на `kernel.controller`: неклассифицированный контроллер без `#[PublicAccess]` → 403 |
| `PublicAccess` (attribute) | Снимает модульный гейт с класса или метода |
| `SystemCompanyRoles` | 5 системных шаблонов с фиксированными UUID (те же значения вставляет миграция) |

**Write-гейты.** POST-only экшены — атрибутом `#[IsGranted(ModuleAccess::X_WRITE)]`;
смешанные `GET+POST` — `denyAccessUnlessGranted()` в теле, иначе атрибут гейтил бы и чтение.
Расставлены во всех пяти группах (Stage 3 — finance/deals/catalog/admin, Stage 4 — marketplace).
Инвариант держит `ModuleWriteGateCoverageTest` (integration): обход идёт по скомпилированной
RouteCollection, мутирующий маршрут без гейта своего модуля роняет тест. Правило fail-closed —
**роут без явного `methods:` считается мутирующим**, потому что роутер принимает на него и POST;
read-страница обязана объявлять `methods: ['GET']`. Маршруты, закрытые не модульным гейтом
(firewall админки, owner-проверка внутри Action, личные настройки, `#[PublicAccess]`),
перечислены в карте политик теста поимённо, и устаревшая запись в ней — тоже падение.

**`ROLE_COMPANY_OWNER` не заменяет модульный write-гейт.** Это глобальная роль из `role_hierarchy`,
её ставит `CreateCompanyOwnerAccountAction` при регистрации: она означает «пользователь зарегистрирован
как владелец компании», а не «владелец активной компании». Владелец компании A, будучи read-only
участником компании B, проходит такой гейт и пишет в компанию B. Пять контроллеров, стоявших только
под ней (Inventory snapshots, MarketplaceAds Ozon load/extract, MarketplaceAnalytics), получили
`MARKETPLACE_WRITE`; глобальная роль оставлена как дополнительный coarse-гейт.
Настоящая per-company проверка — `assertOwner($company)` или Action, сверяющий `$company->getUser()`.

**Owner-only, а не `admin.write`.** Управление шаблонами (`CompanyRoleController`) и
назначение шаблона участнику остаются под `assertOwner`. `module.admin.write` слабее:
участник с ним отредактировал бы свой шаблон и выдал себе `finance:write`. То же для
`ReportApiKeyController::generate/revoke`.

**Exempt-зоны** (свои гейты, модульным не покрыты): `App\Admin\`,
`App\Analytics\`, `App\Notification\`, `App\Telegram\Controller\Admin\`,
`App\Marketplace\Controller\Admin\`, `App\MarketplaceAds\Controller\Api\Admin\`,
плюс точечно `ProfileController`, `UiModeController`, `CompanyController`,
`HomeRedirectController`, `CounterpartySearchController`.

**Инвариант покрытия** проверяется тестом `ControllerAccessCoverageTest`: каждый routed-контроллер
в `src/` либо в карте, либо помечен `#[PublicAccess]`. Новый контроллер в новом неймспейсе
без записи в карте получит 403 — это by design, тест ловит это на CI.

**Лендинг.** `/` → `HomeRedirectController` (`app_home_index`) редиректит на первый доступный
модуль. Финансовый дашборд — `/finance` (`app_finance_index`), React-пилот — `/dashboard`
(`app_dashboard_index`).

**Меню.** `partials/_sidebar.html.twig` и вложенные `_sidebar_marketplace` / `_sidebar_report`
скрывают разделы по `is_granted('module.<group>.read')`. Однородные блоки закрыты целиком,
смешанные — на двух уровнях: блок показывается при доступе хотя бы к одному из своих модулей,
а пункты внутри гейтятся каждый под свой («Справочники» = finance + catalog, «Интеграции» =
admin + finance + marketplace). «1С:Предприятие» = finance при включённом модуле `onec`:
«Документы» видят все с доступом, «Подключения 1С» — владелец. Загрузка файла выписки (Cash) — в «Импорте». «Главная» не гейтится — за ней exempt-редирект.
Админка использует собственный `admin/partials/_sidebar.html.twig` и модульными гейтами
не затронута. Инвариант: `SidebarModuleVisibilityTest`.

**Actions** (`src/Company/Application/`): `SaveCompanyRoleAction` (создание/изменение +
проверка уникальности имени), `DeleteCompanyRoleAction`, `AssignCompanyMemberAccessRoleAction`.
`flush()` живёт только в них — `CompanyRoleRepository`/`CompanyMemberRepository` его не вызывают.

### `src/Company/Security/Module.php`

```php
enum Module: string
{
    case FINANCE = 'finance';          // Cash, Finance, Balance, Report, Loan + Counterparty/ЦФО/ProjectDirection
    case MARKETPLACE = 'marketplace';  // Marketplace, MarketplaceAds, MarketplaceAnalytics, Inventory, Ingestion, MoySklad
    case DEALS = 'deals';
    case CATALOG = 'catalog';
    case ADMIN = 'admin';              // Company (прочее), Billing, Telegram (пользовательские интеграции)
    case SELF_BUYOUTS = 'self_buyouts'; // самовыкупы MarketplaceEconomics: отметки, журнал, управленческий вид отчётов
}
```
Группы `system` нет: `Admin`, `/admin/*` и debug-роуты в exempt-зоне под
`ROLE_ADMIN`/`ROLE_SUPER_ADMIN`. Модуль, который нельзя выдать шаблоном, в enum не нужен.

### `src/Company/Security/AccessLevel.php`

```php
enum AccessLevel: string
{
    case NONE = 'none';
    case READ = 'read';
    case WRITE = 'write';
}
```
`atLeast()` реализует `write ⊃ read`. `allows($module, NONE)` не грантит никому.

## Маршруты — конвенция

```
GET  /{module}/{resource}              — список
GET  /{module}/{resource}/new          — форма создания
GET  /{module}/{resource}/{id}         — просмотр
GET  /{module}/{resource}/{id}/edit    — редактирование

GET  /api/{module}/{resource}          — API список (авторизованный)
POST /api/{module}/{resource}          — API создание
GET  /api/public/{resource}?token=...  — публичный API
```

В `site/assets/react` стандартные острова с `data-props` запускает `shared/lib/mountIsland`. Адреса API и страниц сделок собраны в `features/common/dealRoutes.api.ts` и файлах `*.api.ts` соответствующих экранов. Для коррекции страницы очереди разнесения, сделок и счетов 1С `usePageCorrection` использует только завершённый ответ текущего адреса (`useResource.currentData`).

В `site/assets/react/shared/ui` шапки `vf-ops-head`, пустые состояния, загрузку и ошибки полей отображают `PageHeader`, `EmptyState`, `LoadingState` и `FieldError`. В модулях ESLint проверяет повторение статической разметки. Примеры — [общие компоненты](docs/workflow/react-shared-ui.md).

## API Documentation

**URL:** `https://app.vashfindir.ru/api/doc` (требует авторизации `ROLE_USER`)
**Spec JSON:** `https://app.vashfindir.ru/api/doc.json`

**Инструмент:** `nelmio/api-doc-bundle` (OpenAPI 3.x)

### Coverage

Перечень эндпоинтов здесь не ведётся — он устаревает. Актуальный состав — сама спецификация:
`/api/doc.json` или `bin/console nelmio:apidoc:dump`. Атрибуты `#[OA\*]` стоят у контроллеров
модулей `Analytics`, `Api`, `Cash`, `Company`, `Ingestion`, `MarketplaceAnalytics`, `Shared`.

### Правила документирования

- Атрибуты `#[OA\*]` ставятся над методом контроллера, логика метода не меняется
- Debug- и admin-эндпоинты в OpenAPI не публикуются (см. `path_patterns` в `config/packages/nelmio_api_doc.yaml`)
- Формат ошибок: новый код — `{ "error": { "code", "message" } }` (`site/src/CLAUDE.md`, «Обработка ошибок»); внешний Bearer-API модуля `Api` — `application/problem+json` (`ApiProblem`); существующие legacy-форматы документируются как есть
- Request/Response DTO описываются `#[OA\Schema]` рядом с классом DTO
- Паттерн документирования — см. `PATTERNS.md` раздел 19

### Типы для фронтенда

**Генератор:** `openapi-typescript` (devDep в `site/package.json`)
**Клиент:** `apiFetch` из `client.ts`; чтение экрана — `useResource`
**Путь:** `site/assets/api/`

- `schema.d.ts` — автогенерируется, лежит в git
- `client.ts` — `apiFetch`, единая точка вызова API
- `README.md` — инструкции для разработчиков

**Как регенерировать:** `make api-types` (экспортирует спеку через `bin/console nelmio:apidoc:dump` и запускает `openapi-typescript`)

**CI:** job `api-types-check` в `.github/workflows/deploy.yml` проверяет синхронизацию `schema.d.ts` на каждом PR.

## Messenger: транспорты и воркеры

Источник — `config/packages/messenger.yaml`, `docker-compose*.yml`.

| Транспорт | Воркер (`messenger:consume`) | Что идёт |
|---|---|---|
| `async_sync` | `async_sync` | Внешние HTTP: Ozon accrual/realization/catalog, inventory-загрузка, Cash-импорты, e-mail, MoySklad, задачи ai-service (`SubmitAiTaskMessage`), проверка платежей ЮKassa (`ApplyYooKassaPaymentMessage`) |
| `async_pipeline` | `async_pipeline` | Локальная DB-обработка: Process*-сообщения Marketplace, Ads raw, нормализация inventory, auto-rules, ImportProducts |
| `async_wb_finance` | `async_wb_finance` | `SyncWbFinancialReportDayMessage` (retry до 20 раз) |
| `async_ads` | `async_ads` | Ozon Performance polling (`LoadOzonAdStatisticsRangeMessage`, `FetchOzonAdStatisticsMessage`, `RequestOzonAdBatchMessage`) |
| `ingest_fetch`, `ingest_normalize` | отдельных воркеров нет: DSN общие с `async_sync` / `async_pipeline` | `RunSyncChunkMessage`, `NormalizeRawRecordMessage` |
| `failed` | не потребляется; read-only гейт `app:messenger:failed-queue-check` | Исчерпавшие ретраи сообщения любого транспорта |

## Messenger: очередь `failed` и её мониторинг (R-03)

- **Failure transport один на всю шину:** `failure_transport: failed` → `doctrine://default?queue_name=failed` (`config/packages/messenger.yaml`). Сюда попадают сообщения после исчерпания ретраев любого транспорта (`async_sync`, `async_pipeline`, `async_wb_finance`, `async_ads`, `ingest_*`); `ingest_fetch/normalize` делят Redis-стримы с `async_sync/pipeline`, поэтому в разбивке они видны как исходный транспорт `async_sync`/`async_pipeline`.
- **Хранилище:** таблица `messenger_messages` (id, body, headers, queue_name, created_at, available_at, delivered_at; индекс по `queue_name`), строки с `queue_name = 'failed'`. Сериализатор PHP: заголовки пустые, весь конверт (класс сообщения, `SentToFailureTransportStamp` с исходным транспортом, детали ошибки) — в `body` как `addslashes(serialize(Envelope))`.
- **Время:** `created_at/available_at` Messenger пишет в **UTC** без зоны (`new DateTimeImmutable('UTC')`), в отличие от прикладных таблиц (МСК). `created_at` — момент отправки в `failed` (ретраи исчерпаны), а не создания исходного сообщения.
- **Гейт `app:messenger:failed-queue-check`** (cron 07:32 ежедневно, read-only): `FailedTransportQuery` — агрегатный SELECT (глубина, `MIN(created_at)`, возраст считается в БД как `NOW() AT TIME ZONE 'UTC' − MIN(created_at)`); разбивка по классу и исходному транспорту берётся регулярным выражением из `body` без `unserialize` по выборке из ≤ 500 старейших (покрытие печатается). Ни ACK, ни retry, ни remove, ни UPDATE; наружу уходят только счётчики и имена классов.
- **Политика** (`FailedQueueHealthPolicy`, пороги — параметры `app.failed_queue.*`, границы включительные): очередь пуста — OK; есть сообщения, самое старое моложе 12 ч и их меньше 10 — WARNING (`warning`, в GlitchTip не уходит, exit 0); самое старое ≥ 12 ч **или** глубина ≥ 10 — ERROR (при суточном запуске сообщение краснеет в течение 12–36 ч после сбоя) (`logger->error` → GlitchTip, exit 1). Свежее сообщение один раз уже подняло `critical` из воркера; гейт нужен забытым.
- **Защита от шторма:** один агрегированный `error` на запуск со стабильным текстом `Messenger failed queue unhealthy` (детали — в контексте: `failed_count`, `oldest_age`, `breakdown`), GlitchTip группирует повторы; запуск раз в сутки, поэтому неизменная очередь даёт одно событие в день. Недоступность хранилища — отдельный `error` `Messenger failed queue check unavailable`, а не «очередь пуста».
- **Транзиентные сбои ingestion не попадают в `failed`.** Когда `RunSyncChunkMessage` исчерпал ретраи на `ConnectorTransientException` (5xx/таймаут внешнего API), `SyncJobFailureSubscriber` переводит job в `FAILED` с причиной и ставит `SentToFailureTransportStamp` — штатный отказ Messenger от failure transport. Повтор такого сообщения был бы no-op (терминальный статус), а работу подхватывает следующий плановый запуск. Остальные исключения (баг, `ObjectStorageException`, `UnrecoverableMessageHandlingException`) по-прежнему уходят в `failed`.
- **Починка** — решение человека: `messenger:failed:show|retry|remove`; мутации на проде только по отдельному разрешению Владельца (`docs/maintenance/prod-access.md`). Гейт красный, пока сообщение не разобрано, и это намеренно: ему нечего «починить» самому.

## Redis — назначения

| Назначение | DSN |
|---|---|
| Сессии | `REDIS_DSN` (`redis://site-redis:6379`, prefix `sess_`, TTL 14 дней), без блокировки: изменивший сессию запрос перезаписывает её целиком. Читающий запрос не меняет ничего: `User::__serialize()` не кладёт компании, `metadata_update_threshold` — 3600, срок продлевает `EXPIRE` (`SessionStabilityTest`) |
| Messenger | свой поток на транспорт: `MESSENGER_TRANSPORT_DSN_SYNC` (`…/messages_sync`), `_PIPELINE` (`…/messages_pipeline`), `_ADS` (`…/messages_ads`), `_WB_FINANCE` (`…/messages_wb_finance`) |
| Lock | `REDIS_DSN` + `?prefix=symfony-locks` (`config/packages/lock.yaml`) |
| Кэш-пулы | `REDIS_DSN`: `cache.rate_limiter` (в том числе троттлинг WB finance), `cache.project_direction_import`, `cache.mcp_sessions` (`config/packages/cache.yaml`) |

## Cron-задачи

> Все cron-команды: `docker/cron/app.cron` (supercronic), флаги `--no-interaction --quiet`.
>
> GlitchTip: scheduler не получает `SENTRY_DSN` — supercronic слал бы каждый упавший крон общей карточкой «error running command: exit status 1» поверх ошибки команды. PHP берёт DSN из `CRON_SENTRY_DSN` (`config/packages/sentry.yaml`). Ненулевой exit команды, которая не записала `error`/`critical` (например, `warning` + exit 1), отправляет `ConsoleExitCodeReporter` — одна ошибка с именем команды в тексте, карточка на команду; обрыв команды фаталом PHP (OOM) — «terminated abnormally» из shutdown-функции. Не ловится: SIGKILL (OOM-killer) и фатал до старта команды (загрузка ядра). Репортер работает в любом контейнере с DSN, не только в scheduler: ручной `bin/console` с ненулевым exit без `error` тоже даёт карточку. Молчание самого scheduler — heartbeat `GLITCHTIP_SCHEDULER_HEARTBEAT_URL`.

| Команда | Расписание | Назначение |
|---|---|---|
| **Marketplace — WB** | | |
| `app:marketplace:wb-financial-reports:sync --mode=daily --max-days=1` | `10 3 * * *` | Ежедневное планирование WB financial sync за вчерашний день (date-based команда); задачи — `SyncWbFinancialReportDayMessage` → `async_wb_finance` |
| `app:marketplace:wb-financial-reports:orchestrate --refresh-days-back=14` | `20 3-23 * * *` | Почасовой (с 03:20 до 23:20, 21 прогон в сутки) safe planner: current-month daily/retry/missing/empty recovery, затем rolling refresh последних 14 дней; не больше одной задачи на подключение за прогон |
| `app:marketplace:wb-costs:unrecognized-check --days-back=14` | `40 6 * * *` | Read-only гейт: нераспознанные операции затрат WB за 14 дней у активных seller-подключений (`WbUnrecognizedCostsQuery` по `unprocessed_cost_types`); exit 1 — новый тип операции, один агрегированный `error`. Документы старше окна не краснят гейт |
| `app:moysklad:mapping-bulk:requeue` | `*/10 * * * *` | Переотправка пакетов принятия предложений МойСклад без heartbeat >10 мин; повтор безопасен |
| `app:moysklad:mapping-diagnostics:refresh` | `*/5 * * * *` | Пересчёт отсутствующих или устаревших отчётов диагностики маппинга МойСклад по активным подключениям; только чтение и dispatch, повтор — тот же runId |
| `app:moysklad:mapping-auto-apply` | `30 5 * * *` | Пакет однозначных предложений МойСклад для подключений с включённым автоприменением; один в сутки |
| `app:moysklad:store-balance:daily` | `30 23 * * *` | `SyncStockSnapshotMessage` для подключений с включённой записью складов в Баланс; оценку и проводку ставит снимок |
| `app:moysklad:store-balance:requeue` | `*/15 * * * *` | Повтор оценки складов: последний completed-снимок за 2 дня без прогона, зависший `valuing`/`posting`, `valued` при включённой записи, `partial`, временный сбой старше 30 мин; до 6 попыток |
| `app:marketplace:cost-pl-mapping:sync-default` | `35 4 * * *`, `45 6 * * *` | Частичный базовый маппинг затрат в ОПиУ по шаблону для всех активных SELLER-подключений (ozon, wildberries) — до пересборки 04:45, чтобы новые категории ночи попали в ОПиУ утром. Ручные и отключённые правила не трогает. Повтор в 06:45 — перед гейтом, чтобы категории утренних загрузок не краснили его |
| `app:marketplace:cost-pl-mapping:unmapped-check` | `50 6 * * *` | Read-only гейт: затраты текущего и прошлого месяца без документа ОПиУ, у категории которых нет решения по ОПиУ (`WITHOUT_PL_DECISION`); Ozon — только распознанные коды. exit 1 + один агрегированный `error`; зеленеет, как только статья назначена |
| `app:marketplace:month-preliminary-rebuild` | `45 4 * * *` | Ежедневная пересборка предварительного ОПиУ за текущий месяц для всех активных подключений; вручную `--company-id --marketplace --month=YYYY-MM --stage [--execute]` — один этап за любой месяц, синхронно, без `--execute` только preflight |
| **Marketplace — Ozon** | | |
| `app:marketplace:ozon-listing-catalog:sync` | `40 3 * * *` | Синхронизация каталога листингов Ozon (`SyncOzonListingCatalogMessage` → `async_sync`) |
| `app:marketplace:ozon-financial-reports:sync --days-back=2` | `0 4 * * *` | Планирование Ozon accrual by-day за последние 2 дня (`SyncOzonAccrualByDayMessage` → `async_sync`) |
| `app:marketplace:ozon-financial-reports:freshness-check` | `50 6 * * *` | Read-only гейт: у каждого активного seller-подключения Ozon есть документ начислений за вчера |
| `app:marketplace:ozon-reconciliation:check` | `10 7 * * *` | Гейт сверки: снимки за текущий и прошлый месяц у компаний с активным Ozon seller-подключением |
| `app:marketplace:ozon-realization-poll` | `17 * * * *` | Почасовой опрос отчёта о реализации Ozon; работает только в окне `OzonRealizationPollWindow` |
| `app:marketplace:ozon-realization-catchup` | `30 5 * * *` | Догоняющее применение загруженных, но не применённых отчётов за последние закрытые месяцы |
| `app:marketplace:ozon-realization-check` | `20 7 * * *` | Гейт: отчёт о реализации получен и применён (активен с 9-го по 16-е число) |
| `app:marketplace:ozon-realization-unapplied-check` | `25 7 * * *` | Read-only гейт: загруженные, но не применённые отчёты о реализации |
| **Inventory** | | |
| `app:inventory:ozon-daily-sync` | `5 4 * * *` | Диспатч загрузки Ozon Inventory snapshot по активным Ozon SELLER подключениям |
| `app:inventory:wb-daily-sync` | `15 4 * * *` | Диспатч загрузки Wildberries Inventory snapshot по активным WB SELLER подключениям |
| `app:inventory:stock-freshness-check` | `30 5 * * *` | Read-only гейт: у каждого активного подключения есть свежий снимок остатков |
| `app:inventory:unmapped-stock-check` | `40 5 * * *` | Read-only гейт: нет новых остатков по вариантам, которых нет в каталоге маркетплейса |
| `app:inventory:ozon-supplies-sync` | `50 5 * * *` | Поставки Ozon в пути из снимка `ozon.supplies` ozon-fetcher → строки `in_supply` дня |
| **MarketplaceAds** | | |
| `app:marketplace-ads:daily-sync` | `30 4 * * *` | Создаёт `AdLoadJob` за вчера для компаний с подключением Ozon Performance |
| `app:marketplace-ads:reconcile --marketplace=ozon --all-active --days-back=14 --include-rate-limited` | `10,40 6-23 * * *` | Дозагрузка пропущенных дат рекламных расходов Ozon за 14 дней |
| `app:marketplace-ads:ozon-poll-reports` | `*/2 * * * *` | Legacy Messenger-pipeline: per-UUID polling (оставлен до Task-11.9b) |
| `app:marketplace-ads:scheduler` | `* * * * *` | Берёт один PLANNED batch → POST `/statistics` → IN_FLIGHT |
| `app:marketplace-ads:poller` | `* * * * *` + второй запуск со сдвигом 30 с | Обрабатывает все IN_FLIGHT: poll + download + финализация |
| `app:marketplace-ads:finalizer` | `* * * * *` | RUNNING jobs → COMPLETED / FAILED / PARTIAL_SUCCESS |
| `app:marketplace-ads:wb-daily-spend` | `15 6 * * *` | Загрузка расхода рекламы WB за завершённый день с распределением по nmId |
| **Ingestion** | | |
| `app:ingestion:run-incremental --resource=<wildberries_orders_marketplace|wildberries_orders_statistics>` | `39`, `41` минута каждого часа | Почасовой обход заказов WB, отдельная строка на ресурс (заказы Ozon — `ozon-fetcher`) |
| `app:ingestion:run-incremental` | `0 3 * * *` | Суточный обход остальных (финансовых) ресурсов |
| `app:ingestion:orders:refresh-statuses` | `47 * * * *` | Почасовой перепрос статусов заказов |
| `app:ingestion:reap-stale-jobs` | `52 * * * *` | Перевод застрявших `OPEN`/`RUNNING` задач в `FAILED` (`stale_no_progress`) |
| `app:ingestion:normalize-pending --limit=50` | `*/10 * * * *` | Safety net: повторный dispatch `NormalizeRawRecordMessage` для записей, оставшихся `PENDING` |
| `app:ingestion:ozon-accrual:rolling-refresh --days-back=45 --limit=50 --execute` | `30 2 * * *` | Rolling-refresh Ozon accrual за 45 дней |
| `app:ingestion:ozon-accrual:daily-maintenance --days-back=45 --execute` | `15 5 * * *` | Ежедневное обслуживание таксономии категорий Ozon accrual по сохранённым by-day raw |
| `app:ingestion:ozon-accrual:reconcile-financial-projection --days-back=30 --execute --dispatch-normalization` | `45 5 * * *` | Сверка финансовой проекции Ozon accrual с очередью нормализации |
| `app:ingestion:ozon-accrual:reconcile-financial-projection --days-back=30 --execute --repair-enrichment-only` | `30 6 * * *` | Ремонт только enrichment у проекции Ozon accrual |
| `app:ingestion:ozon-accrual:verify-rolling-refresh --days-back=45 --limit=100` | `45 6 * * *` | Проверка результата rolling-refresh |
| `app:ingestion:raw:prune --dry-run` | `50 5 * * *` | Retention сырья: СОЗНАТЕЛЬНО `--dry-run` — печатает, сколько записей и байт ушло бы; `--execute` — решение Владельца |
| `app:ingestion:ozon-performance:daily-load --window=month-to-date` | `25 7 * * *` | Планирование Ozon Performance ingestion с начала месяца до вчерашнего дня; HTTP-загрузка выполняется `ingest_fetch` worker'ом |
| `app:marketplace-ads:ozon-search-promo:sync` | `30 8 * * *` | Оплата за заказ Ozon из загруженных отчётов по заказам — в рекламную статистику по SKU, месяц вчерашнего дня |
| **Инфраструктура** | | |
| `app:source-facts:pull` | `*/15 * * * *` | Забор пачек фактов из ozon-fetcher (`source-fact-envelope` v1) в `sf_*`, ack после commit; недоступен — WARNING; нарушение контракта списка — ERROR |
| `app:source-facts:health-check` | `10 9 * * *` | Гейт приёма фактов: карантин или поток без применённых пачек > 36 ч — ERROR, exit 1 |
| `app:marketplace-ozon:translate` | `5-59/15 * * * *` | Перевод начислений Ozon by-day из `sf_fact` в канон `mo_operation`; день — транзакция; сбой дня — ERROR в конце прогона |
| `app:marketplace-ozon:translate --relink` | `57 6 * * *` | То же + повторный перевод дней с операциями без листинга (листинг появился после перевода) |
| `app:marketplace-economics:refresh` | `10-59/15 * * * *` | Пересчёт витрины экономики SKU по дням, заменённым в каноне; день — транзакция; сбой дня — ERROR в конце прогона |
| `app:marketplace-economics:refresh --recent=45` | `15 7 * * *` | То же + все дни с операциями за 45 суток (себестоимость и реклама легаси меняются без отметки в каноне) |
| `app:marketplace-pl-projection:sync-template --all --execute` | `40 * * * *` | preset-правила «вид операции → статья ОПиУ» компаний с операциями канона — по шаблону платформы; custom не трогает; в ОПиУ не пишет |
| `app:marketplace-economics:health-check` | `30 9 * * *` | Гейт витрины: Σ витрины дня ≠ Σ канона, заменённый день не пересчитан > 60 мин или нераспределённое за 7 дней > 1 % затрат — ERROR, exit 1 |
| `app:marketplace-economics:weekly-report` | `0 9 * * 1` | Отчёт R3 «Неделя»: сводка и xlsx за прошлую неделю владельцу (почта) и в Telegram; `ECONOMICS_WEEKLY_REPORT_COMPANIES`; сбой компании — ERROR, exit 1 |
| `app:marketplace-wb:translate` | `7-59/15 * * * *` | Перевод дневного отчёта WB из `sf_fact` в канон (все кабинеты); `--relink` — `58 6 * * *` |
| `app:marketplace-wb:health-check` | `25 9 * * *` | Гейт переводчика WB — как у Ozon, только по включённым компаниям |
| `app:marketplace-ozon:health-check` | `20 9 * * *` | Гейт переводчика Ozon: код без решения в карантине > 24 ч, непереведённый день, канон ≠ перевод за 45 дней или кабинет отстал больше D−2 — ERROR, exit 1 |
| `app:marketplace-funnel:translate` | `9-59/15 * * * *` | Воронка продаж (`MarketplaceFunnel`): факты воронки Ozon и WB из `sf_fact` → `mfn_row`, все кабинеты |
| `app:marketplace-funnel:health-check` | `43 9 * * *` | Гейт воронки: непереведённый день или строки таблицы расходятся с переведённым — ERROR, exit 1 |
| `app:marketplace-orders:translate` | `11-59/15 * * * *` | Заказы по дню заказа (`MarketplaceOrders`): факты заказов Ozon и отчёта о реализации WB из `sf_fact` → `mord_line` |
| `app:marketplace-orders:health-check` | `44 9 * * *` | Гейт заказов: непереведённый день, строки расходятся с переведённым или статус Ozon вне словаря — ERROR, exit 1 |
| `app:service-gateway:coverage:refresh` | `*/10 * * * *` | Витрина покрытия ozon-fetcher из `GET /internal/coverage` (ServiceGateway); недоступен — WARNING, витрина прежняя; нарушение контракта — ERROR |
| `app:ai-service:import-results` | `*/5 * * * *` | Импорт результатов ai-service курсором с ack (ServiceGateway → потребители, напр. Cash); выключено (нет адреса или токена) — exit 0; недоступен — WARNING; нарушение контракта — ERROR |
| `app:cash:recover-payment-intake` | `*/5 * * * *` | Повторная отправка `CashTransactionsChanged` после подтверждения MCP-черновиков (сбой отправки после commit); сбой компании — ERROR, exit 1 |
| `app:cash:reconcile-payment-plans --nightly --execute` | `23 3 * * *` | Сообщение ReconcilePaymentPlansMessage в async_pipeline на компанию с открытыми планами за 90 дней включительно. |
| `app:cash:fx-rates:sync` | `17 */6 * * *` | Курсы ЦБ РФ (USD, EUR, KZT) в `fx_rate`: хвост с последнего сохранённого дня, первый запуск — история с 01.01.2020; ЦБ недоступен (нет ответа, не 200, вместо XML заглушка) — WARNING и exit 0; XML не по контракту, курсов нет вовсе или последний старше 14 дней — один ERROR и exit 1 |
| `app:cash:ai-categorize --all-enabled` | `25 * * * *` | Все подключённые к ИИ компании, в том числе без новых операций (запись в журнале запусков нужна гейту «тишины»): автоприменение по флагу компании, затем постановка ИИ-подсказок статей ДДС; сбой компании — ERROR, остальные идут дальше |
| `app:ai-service:health-check` | `50 * * * *` | Гейт «тишины» ИИ (`docs/workflow/health-gates.md`): компания без запуска > 3 ч или половина результатов `failed` — ERROR, exit 1 |
| `app:storage:healthcheck` | `*/5 * * * *` | Синтетическая проверка объектного хранилища (write→read→delete); сбой → `error` → GlitchTip |
| `app:billing:expiry-reminders` | `0 10 * * *` | Напоминания владельцам об окончании оплаты (7/3/1/0 дней, пробный — 3/0) → `async_sync`; отправленные пропускает, дубль отсекает handler (`billing_expiry_reminders`); сбой постановки — exit 1 + один `error`, повторный запуск безопасен |
| `app:billing:yookassa-sync` | `*/10 * * * *` | Сверка незавершённых онлайн-оплат с ЮKassa (потерянное уведомление); без ключей выходит сразу |
| `app:mailer:healthcheck` | `7 * * * *` | Проверка SMTP без отправки письма; сбой → `error` + exit 1 |
| `app:directories:integrity-check` | `37 7 * * *` | Read-only гейт справочников: соседние статьи ОПиУ, ДДС и Баланса с одинаковым названием; exit 1 + один агрегированный `error`; деревья ОПиУ без кодов шаблона — справочный `info` |
| `app:messenger:failed-queue-check` | `32 7 * * *` | Read-only гейт очереди `failed`: глубина и возраст; ERROR при возрасте ≥ 12 ч или глубине ≥ 10 |
| `app:disk:healthcheck` | `34 7 * * *` | Read-only гейт диска хоста (каталог данных Docker через overlay): заполнение по inode и по байтам; ERROR + exit 1 при ≥ 85% |
| `app:cash:integrity-check` | `43 7 * * *` | Read-only гейт ДДС: задания файлового импорта, потерянные дольше 24 ч, `allocated_amount` ≠ сумме живых документов ОПиУ, журналы импорта без времени завершения дольше 24 ч (предикаты команд ремонта); exit 1 + один агрегированный `error`; Redis недоступен — отдельный `error` |
| `app:finance:verify-pl-register` | `44 7 * * *` | Read-only сверка регистра ОПиУ с документами по всем компаниям; расхождение — exit 1 + один агрегированный `error`, починка — `app:finance:recalc-pl-register` |
| `bank-sync:alfa:certificates-check` | `50 7 * * *` | Read-only гейт без сети: сроки сертификатов канала Альфы — CA серверов банка (`config/bank_sync/alfa/ca-bundle.pem`) и клиентский из `ALFA_TLS_CERT_PATH` (пусто — «не настроен», exit 0). ≤ 30 дней — `warning`; ≤ 14 дней, истёк или файл не читается — exit 1 + один агрегированный `error`. Клиентский сертификат — по серийному номеру (в CN — ФИО); также сертификаты подписи `id_token` из `ALFA_{SANDBOX,PROD}_ID_SIGNING_CERT_PATH` (пусто — «не настроен») |
| `bank-sync:alfa:consents-sync` | `52 7 * * *` | Сверка сроков согласий Alfa ID (раздел «BankSync → Cash»): Alfa ID не настроен или нет подключений — exit 0; истекающие, истёкшие (→ `revoked`), не найденные в банке или занятые — один агрегированный `warning` с ID подключений; отказ в токене приложения или канал не настроен — exit 1 + один `error`; банк недоступен — `warning` + exit 1, данные не тронуты |
| heartbeat GlitchTip (`wget` на `$GLITCHTIP_SCHEDULER_HEARTBEAT_URL`) | `*/30 * * * *` | Сигнал живости scheduler'а; пропускается, если переменная не задана |

The production PHP CLI image used by workers and the scheduler disables only
the dynamic-load entry for `opcache.so`, which is not needed in this runtime
and cannot resolve `zend_jit_status` on the current Alpine/musl build. The
image build fails if the entry is not disabled or the startup warning remains.
The production PHP-FPM image and its opcache configuration are unchanged.

**Правила для новых cron-команд:**
- Класс в `src/{Module}/Command/`, `final class`, `#[AsCommand]`
- `LockableTrait` обязателен если команда может идти дольше интервала запуска
- Нет `Request`/`Session`/`Security` — CLI-контекст, companyId из аргумента/итерации по БД
- Per-item try/catch: сбой одной компании / одной записи не прерывает весь запуск
- Exit code: `Command::SUCCESS` / `Command::FAILURE`

**Отключённые WB-запуски и чем они заменены.** В `app.cron` этих строк больше нет —
знание живёт здесь, чтобы расписание читалось как расписание, а не как архив.

| Что отключено | Когда и почему | Чем закрыто сегодня |
|---|---|---|
| `app:marketplace:wb-daily-sync` (`0 3 * * *`) | После TASK-028-FIX. Команда сохранена для backward compatibility и диспатчит уже новое `SyncWbFinancialReportDayMessage` | `app:marketplace:wb-financial-reports:sync --mode=daily` в 03:10 |
| `wb-financial-reports:sync --mode=refresh14` (`*/30 6-23 * * *`) | Дублировал работу оркестратора | `wb-financial-reports:orchestrate --refresh-days-back=14`, rolling refresh последних 14 дней |
| `wb-financial-reports:sync --mode=missing` (`10 * * * *`) | Там же | Тот же оркестратор: режимы `daily/retry/missing/empty` |

**Удалённые закомментированные cron-строки (legacy, не возвращать).**

| Что удалено | Почему | Чем закрыто сегодня |
|---|---|---|
| `app:cash:auto-rules:enqueue` (`*/5 * * * *`) | Автоправила ДДС работают событийно (`CashTransactionAutoRulesListener` → `ApplyAutoRulesForTransaction`); команда требует `companyId`, а строка без аргумента неработоспособна; возврат cron породил бы дублирующую массовую работу | Событийный путь. Сама CLI-команда остаётся ручным инструментом (по компании), на неё ссылается страница «Авто-правило прим.» |
| `app:money-account:snapshot` (`10 2 * * *`) | Команды не существует; ночной пересчёт остатков как обязательное задание не нужен | `AccountBalanceService::recalculateDailyRange` из записывающих путей и CLI `app:daily-balance:recalc` вручную |

## Конфигурация — где что лежит

```
config/
├── packages/
│   ├── doctrine.yaml      ← маппинг Entity по модулям
│   ├── messenger.yaml     ← routing Messages по транспортам
│   ├── security.yaml      ← firewall, роли, rate limiting
│   ├── monolog.yaml       ← каналы логирования
│   └── test/              ← переопределения для тестов
├── routes.yaml            ← маршруты по модулям
├── services.yaml          ← tagged services, interface bindings
└── pnl_template.yaml      ← бизнес-конфигурация шаблона PnL
```

Готовые блоки конфигурации нового модуля — docs/workflow/new-module.md

## Чувствительные данные — шифрование

Сервис: `App\Shared\Security\Service\SodiumFieldEncryptionService`

**Что шифруется обязательно:** API-ключи маркетплейсов, OAuth client_secret, токены банков.

```php
// Шифрование перед сохранением (в Action или Entity-сеттере)
$encrypted = $this->encryption->encrypt($plaintext);
$connection->setApiKey($encrypted);

// Расшифровка при использовании (в Infrastructure/Api-клиенте)
$apiKey = $this->encryption->decrypt($connection->getApiKey());
```

**Правила:**
- Шифровать в Action до `flush()`, не в Controller
- Расшифровывать только в Infrastructure-слое (API-клиент), не в Controller / Facade
- Не логировать plaintext — ни в DEBUG, ни в Sentry контексте
- Ротация ключей — `app:security:rotate-keys` (dry-run по умолчанию, `--execute`,
  `--module=<имя>`), порядок — `docs/maintenance/encryption-key-rotation.md`.
  Команда собирает `SecretRotatorInterface` по тегу; ротатор живёт в модуле-владельце,
  читает и пишет через DBAL с условием «значение не изменилось с момента чтения», не
  коммитит — порция из 100 секретов = транзакция команды.
  `app:marketplace:rotate-connection-keys` — устаревшая обёртка над
  `--module=marketplace`

**Как добавить зашифрованное поле в новую Entity:**
1. Хранить как `string` в БД (не отдельный тип)
2. Getter возвращает зашифрованную строку — расшифровка на стороне вызывающего
3. Добавить в `ARCHITECTURE.md` в список чувствительных полей
4. Реализовать `SecretRotatorInterface` в модуле (образец — `BankSyncSecretRotator`) и
   добавить строку в таблицу тега `app.security.secret_rotator`: поле без ротатора
   станет нечитаемым после удаления старого ключа

## ADR — Architecture Decision Records

> Ключевые решения принятые в Projects-чатах. Дата · модуль · что решили · почему.

| Дата | Область | Решение | Причина |
|---|---|---|---|
| 2027-01-01 | Frontend | Клиентские экраны постепенно уходят с Twig. Этап 1 — React-острова и JSON API в `site/`, контракт API до кода, старый экран удаляется вместе с заменой. Этап 2 — перенос в `apps/account`, отдельным решением. Не переводятся письма и легаси-экраны маркетплейсов; админка вне решения. Правила — `CLAUDE.frontend.md`, «Переход с Twig на React» | Решение Владельца. Экраны и API в `site/` уже работают, а бизнес-разделы `apps/account` — заглушки; два переезда сразу (Twig → React и смена дизайн-системы и сессии) дороже и рискованнее. Цена — интерфейс островов при переносе придётся адаптировать под ДС `apps/` |
| 2026-11-14 | ai-service / technical eval | **Отменено 2026-11-23 (код удалён, 2.244).** Ночная проверка имеет отдельные ai_eval_run/ai_eval_budget/ai_eval_call и eval-worker того же image; ai-task/company usage не используются. Резерв до HTTP, settlement известной usage, неизвестный резерв сохраняется; caps30/day900/month MSK,164/job82/model. API вычисляет общий с worker fingerprint; terminal report immutable, lease expiry не повторяет оплаченные cases. | Согласованный владельцем технический контроль качества и расходов, без платёжных сумм/ПДн в state; бизнесочередь не блокируется. |
| 2026-11-14 | ai-service / PaymentIntake | **Отменено 2026-11-23 (код удалён, 2.244).** Необязательный `TaskSpec.prepare_output(input, output, CheckContext)` после parse и до неизменных checks; результат повторно валидируется outputschema. PaymentIntake переводит неподтверждённые optionalполя в null/unknown+вопрос и явно исключает справочные итоги; критические ошибки денег/ID/privacy остаются отказом. Остальные задачи defaultNone. | Нельзя терять проверяемые кандидаты из-за неподтверждённого paid или принимать reference total как новый платёж; окончательный финансовый факт подтверждает человек вSymfony. |
| 2026-03-28 | Infrastructure | Redis: БД0=сессии, `/messages`=Messenger, `prefix=symfony-locks`=Lock | Изоляция назначений, один инстанс |
| 2026-03-28 | Infrastructure | Messenger worker: `--time-limit=3600`, `restart: always` | Утечки памяти при долгих воркерах |
| 2026-04-23 | MarketplaceAds | Ozon batch: один POST на один `RequestOzonAdBatchMessage` | Ozon лимит «1 активная выгрузка на аккаунт», FIFO Redis сериализует |
| 2026-04-23 | MarketplaceAds | `FOR UPDATE SKIP LOCKED` в `findNextPlanned()` | Защита от race condition при параллельных cron-тиках |
| 2026-04-23 | MarketplaceAds | `pollOneReport()` вместо `/statistics/list` | Инцидент 23.04.2026: list возвращал total=0 при реальных OK отчётах |
| 2026-04-27 | Marketplace | Откат soft-mode в `CloseMonthStageAction` | Preflight должен быть строгим; soft-режим создавал непредсказуемые результаты |
| 2026-05-11 | Inventory | `present` хранится как `quantity`, `reserved` как `reservedQuantity`, без `StockStatus::Reserved` | `reserved` — количественная компонента текущего остатка, а не отдельное физическое состояние товара |
| 2026-05-11 | Inventory | Нормализация raw snapshot запускается через `async_pipeline` после completed raw-загрузки | Raw-загрузка = внешний HTTP, нормализация = локальная DB-heavy обработка |
| 2026-05-11 | Inventory | Маппинг Inventory → Marketplace идёт через MarketplaceFacade по `sourceSku` | Соблюдение границ модулей и запрет прямого импорта Marketplace repository/service |
| 2026-09-28 | Marketplace | Preflight COSTS: нераспознанная затрата — категория вне каталога (`OzonCostCategory` / `WbCostCategory`, плюс легаси `ozon_other_service`); затраты без решения по ОПиУ блокируют. Блокируют только финальное закрытие (`PreflightMonthCloseCommand::$preliminary`); WB вне каталога — только без маппинга | Проверка искала лишь `ozon_other_service`, а by-day пишет `ozon_unknown_*`; затраты без маппинга молча выпадали из ОПиУ. Оперативный ОПиУ не должен замирать на новой услуге |
| 2026-09-28 | Marketplace | Оперативное закрытие затрат Ozon берёт только распознанные коды (`OzonCostCategory::recognizedCodes()`); фильтр один на `UnprocessedCostsQuery` и `MarkProcessedQuery` — `PreliminaryCostFilter` | Раньше исключалась только `ozon_other_service`, а `ozon_unknown_*` из by-day попадали в оперативный ОПиУ; определение «нераспознанного» расходилось с preflight |
| 2026-10-04 | Marketplace | Финальное закрытие месяца блокируется неполными днями WB-периода (`report_days_ready`), а после привязки строк — инвариантом «ничего подходящего не осталось» с откатом; оперативное закрытие — только предупреждение | R-04/M-01: месяц закрывался при `failed`/`conflict` днях и непривязанных строках; на проде июнь b57d7682 закрыт финально при дне в `conflict` |
| 2026-10-30 | ai-service | ИИ-задачи — отдельный Python-сервис с общим pipeline `prepare → generate → parse → verify → decide → finalize`; вердикт решают проверки, высокий риск никогда не принимается автоматически | Модель не источник цифр: проверяемость и единый путь для всех задач |
| 2026-10-30 | ai-service | LLM Gateway: провайдеры через адаптеры по семейству API (OpenAI-совместимый, Anthropic, YandexGPT), маршрут задачи в `routes.yaml`, режимы `single`/`fallback`, `vote` — этап 2 | Минимум 3 модели без зашитого провайдера; задачи SDK не импортируют |
| 2026-10-31 | ai-service | Провайдеры моделей — только через свой шлюз `ai.vashfindir.ru`, сервис предъявляет токен шлюза; сторож `base_url` при старте | Ключи провайдеров не живут на app: компрометация app не раскрывает ключи, отзыв — смена токена (решение Владельца 31.10) |
| 2026-10-30 | ServiceGateway | Обмен с ai-service — pull: Symfony ставит задачу (`Idempotency-Key`) и забирает результаты курсором с ack; сервис не пишет в Symfony | Сервис не знает о БД Symfony; повтор безопасен с обеих сторон |
| 2026-10-30 | Cash | ИИ-категоризация ДДС — сначала только подсказки с решением человека; запись задачи (ключ, payload) и строки подсказок пишутся до постановки с предсказанным `task_id`, задача без ответа переотправляется тем же ключом и payload | Автоприменение — после периода подсказок (решение Владельца); падение между commit и dispatch или потерянное сообщение не теряют задачу, запоздалый ответ принимается |
| 2026-11-13 | MarketplaceAds | `MarketplaceAds` — легаси на тех же условиях, что `Ingestion` и `Marketplace`: только исправления, без которых ломается прод, и удаление. Загрузка и разнесение рекламы переходят в переводчики каналов нового контура (`MarketplaceOzon`, `MarketplaceWb`, `docs/tasks/marketplace-profit-pipeline/DATA.md`); до перехода текущие cron и данные модуля работают без изменений | Разнесение рекламы зависит от канала (Ozon CPC, оплата за заказ, ALL_SKU_PROMO; WB `upd` + `fullstats`) и в новой схеме принадлежит переводчику канала (решение Владельца) |
| 2026-11-13 | Marketplace, Ingestion | `Ingestion` и `Marketplace` — легаси: только исправления, без которых ломается прод, и удаление. Новых возможностей там нет, данные маркетплейсов для экономики, сверок и ОПиУ идут в новый контур (проектируется, `docs/tasks/marketplace-profit-pipeline`). Исключение — живая зона `Marketplace`: листинги (`MarketplaceListing`, `MarketplaceListingBarcode`, `MarketplaceListingTag`, их фасады) и себестоимость по датам (`MarketplaceInventoryCostPrice`): развиваются как прежде | Аудит 13.11 (`docs/tasks/marketplace-profit-pipeline/AUDIT.md`): оба модуля смешивают загрузку, хранение, классификацию и учёт; `Marketplace` — 555 файлов, 487 записей baseline, 119 из 273 коммитов с августа — исправления и ремонт (решение Владельца) |
| 2026-12-18 | Marketplace | Подключения (`MarketplaceConnection`, страница `/marketplace/connections` с настройками и формами создания) — живая зона `Marketplace`, как листинги: развиваются как прежде. Ремонтные кнопки легаси-конвейера на странице (синхронизация за период, реализация Ozon, переобработка) остаются легаси | Подключения — хранилище ключей и для нового контура (`/internal/marketplace-connections` читают сервисы-загрузчики), их интерфейс нужен независимо от судьбы легаси-конвейера (решение Владельца 18.12) |
| 2026-12-15 | Внешние источники, OneC | Любой внешний источник проходит пять слоёв: подключение (учётные данные, статус, привязка «их объект → наш») → сырьё как пришло, неизменяемое, с ключом повтора источника → перевод в DTO нашего модуля (непонятное — карантин, не догадка) → запись только через фасад модуля-владельца данных с ключом `(company_id, import_source, external_id)` → контроль (журнал, свежесть, сверка итогов источника). Push и pull различаются только подключением. Общего фреймворка нет — соглашение. Один денежный счёт получает выписку из одного источника. MVP 1С: подключение, выписки в ДДС через `CashFacade::importBankStatementDay()`, по плану счета покупателям с позициями `items` — общий реестр внешних источников, только показ; счета поставщиков и `coverage` не загружаются (`docs/tasks/onec-mvp/plan.md`) | BankSync, OneC и MarketplaceRawFacts решали одну задачу тремя способами; два источника в одном счёте дают дубли с разными `external_id` (решение Владельца) |
| 2026-10-30 | Cash | Автоприменение ИИ-подсказок — только по флагу компании и при открытых воротах (≥ 100 решений людей по уверенным подсказкам, точность ≥ 0.95); разбивка `auto`, статус `auto_applied`, исправление человеком считается ошибкой и закрывает ворота | Ошибочная статья тихо искажает ДДС и ОПиУ; автоприменение должно опираться на измеренную точность на данных компании и само выключаться при её падении |

## Модуль Analytics

### Analytics dashboard: валюта Cash-виджетов

- `GET /api/dashboard/v1/snapshot` принимает `currency` из `FiatCurrency` и
  по умолчанию использует `RUB`. Ответ возвращает выбранную валюту в
  `context.cash_currency`; cache key, telemetry, warmup и Cash drilldowns
  содержат тот же код валюты.
- Free cash, зарезервированные фонды, inflow/outflow, CAPEX, cashflow split и
  top-cash фильтруются по валюте до `SUM`. Revenue, profit и top-P&L не зависят
  от Cash currency selector и сохраняют текущую семантику ОПиУ.
- Список операций и XLSX export используют единый `CashTransactionFilters` и
  поддерживают `currency`; company scope применяется независимо от фильтра,
  а пустой параметр сохраняет прежний список всех валют без их агрегации.
- Home и dashboard UI сохраняют выбранную RUB/USD/EUR/KZT валюту в URL и
  передают её в snapshot API. Server-rendered Home balance учитывает только
  активные счета выбранной валюты; URL без параметра намеренно означает RUB.

- React-дашборд `/dashboard` использует общий PeriodFilter. Параметры `preset=day|week|month`
  сохраняют серверные границы UTC (неделя и месяц целиком); остальные пресеты и произвольный
  диапазон передаются как `from`/`to`. Выбор периода сохраняется в истории URL.

### Legacy dashboard: динамика остатка

- `GET /api/finance/dashboard/balance-dynamics` принимает `period=30|60|90`
  (default `30`) и `currency=RUB|USD|EUR|KZT` (default `RUB`). Компания всегда
  берётся из authenticated active-company context.
- Остаток каждого дня — сумма активных счетов выбранной валюты на конец дня:
  последний snapshot не позже даты либо opening balance, если snapshot ещё не
  создан. До даты открытия счёт в сумму и проверку порога не входит. Fallback на
  opening balance нужен только до первого snapshot; актуальность snapshot-ов
  обеспечивает штатный cash balance recalculation.
- Если за весь период нет ни одного активного счёта выбранной валюты, endpoint
  возвращает `points: []`: это empty state графика, и линии потоков также не
  строятся.
- Потоки агрегируются по `CashTransactionSplit` со знаком transaction direction
  и тем же dashboard scope, что сверка ДДС: без transfer, deleted, technical и
  unallocated строк. Потоки сохраняют исторические операции неактивных счетов,
  как отчёт ДДС; фильтр active применяется только к линии текущих остатков. Все
  суммы API — decimal strings, без FX и float arithmetic.
- Legacy `/finance` монтирует React-виджет в
  `#finance-balance-dynamics-root` через отдельный Vite entry
  `finance_balance_dynamics`; app-mode `/finance` и `/dashboard` этот entry не
  подключают.
- Виджет имеет независимый от KPI период 30/60/90 дней, строит native SVG без
  chart-зависимости и подключает переиспользуемые стили
  `assets/styles/components/financial-chart.css`.

## Модуль Api

### Api — внешние Bearer-ключи и подготовленные права (api-management)

`Api/Entity/ApiKey`: UUID v7, scalar companyId, publicIdentifier unique, SHA-256 secretHash (не сериализуется/не журналируется), name, createdBy, UTC createdAt/expiresAt/revokedAt/lastUsedAt; optimistic version. PostgreSQL timezone-aware timestamps сохраняют абсолютную границу90 суток при hydration в любой зоне.

`CreateApiKeyAction(companyId,userId,name): CreatedApiKey`, `RenameApiKeyAction(companyId,userId,keyId,name): ApiKey`, `RevokeApiKeyAction(companyId,userId,keyId): ApiKey` сверяют фактического владельца через CompanyFacade внутри транзакции; Shared AuditLog пишется атомарно по allowlist. No-op не создаёт аудит. Отзыв не восстанавливается. DTO выдачи секрета запрещает PHP serialization; SECRET лишь в непосредственном no-store ответе.

`AuthenticateApiKeyAction(token,publicCompanyId,ip): ApiPrincipal` — общий validator для UI и stateless firewall `/api/external/v1/`. Bootstrap `ApiKeyRepository::findOneByPublicIdentifier` — документированное company-scope исключение; проверяет secret/expiry/revoke и CompanyFacade resolution, затем все операции scoped. Principal несёт company/key, роль ROLE_EXTERNAL_API без пользовательской роли. Request context создаётся сервером и не принимает actor/channel/request ID клиента. `auth/check` требует ApiAccess(CONNECTION); отсутствие политики закрывает endpoint. Выбранные предметные scopes могут сохраняться, действующие пока пусты. 60/min/key, failed-auth20/min/IP; no-store + Problem Details. Старый ReportApiKey полностью независим.

`Ingestion` session filter обслуживает только User; Shared AuditContext берёт API company из principal и не читает сессию. Подключение предметных модулей через Facade→общий Action и дальнейший аудит каналов — отдельная задача; [обязательный контракт](site/src/Api/readme.md).

Public ID schema diff caveat: DBAL introspects `nextval()` as autoincrement/default-null, unlike the non-PK generated ORM mapping. The resulting `companies.public_id` schema difference is accepted and MUST NOT be applied. Keep its explicit mapping/DB default: removing it can generate DROP DEFAULT and break old inserts omitting public_id. See Version20260913090000 docblock.

`ApiScopeCatalog`: explicit resources/actions/presets, all disconnected. `ApiScopePolicy::effectiveScopes(selected,enabled,connected)` даёт только известное пересечение. ApiKey хранит JSON selectedScopes/enabledResources с пустыми defaults. `SaveApiKeyPermissionsAction(companyId,userId,keyId,selectedScopes,enabledResources,expectedVersion): ApiKey` проверяет владельца и optimistic version под scoped row lock;409 требует перечитать, unknown scope/enable disconnected422, no-op без аудита. Отдельная миграция20260913090200; подключение модуля не включает ресурс старого ключа. Principal несёт preparedScopes/effectiveScopes, ApiAccessSubscriber требует известный effective scope либо auth.check; тестовые endpoints толькоenv=test.

## Модуль Balance

Счета выбора передают articlePath от корня до статьи как список id и name. Для проводок сохраняются ограничения архива всей цепочки.

Навигация Баланса группирует страницы в отчёты, документы, структуру, периоды и настройки. Вкладки локальны для отчётов, структуры и настроек. Настройки доступны с правом `manage`.

Страницы периодов, установки остатка, прав доступа, начала учёта, синхронизации, формы статьи и истории используют React и JSON API `/api/balance`. Сохранены GET-адреса страниц и `/balance/sync/status` для ДДС. Изменения через API требуют `X-CSRF-Token` для `balance_api`.

`PeriodChecks` обслуживает `GET /api/balance/periods/check` и повторную проверку в транзакции закрытия под блокировкой книги. Комментарий закрытия необязателен. Для повторного открытия нужно основание. При закрытии в историю попадают результаты проверок и число черновиков.

`postTargetCorrection` сохраняет и проводит новую или обновлённую корректировку атомарно. Нужны оба права `prepare` и `post`. Отказ проведения откатывает и сохранение. `GrantBalanceAccessAction` проверяет исходные права и записывает всю пачку в одной транзакции. Бывшему участнику права можно только снимать. `BalanceHistoryQuery` разрешает ссылки в пределах компании пакетами и учитывает предыдущую версию за границей страницы.

Владелец получает пакет статусов через `BalanceFacade::cashStatuses`. Сводка учитывает зарегистрированные источники ДДС, меньшую из текущей даты источника (`CashFacade::balanceSourceSummaries`) и даты заменяемой проводки. Аренда задания означает обработку. Исход попытки записывается в balance_audit_events с типом cash_sync в транзакции обработчика. Повтор возвращает только остановленные ошибки в существующую очередь.

Документ сохраняет `SaveBalanceDocumentAction`: проведение — `BalanceLedgerService::saveAndPost` с правами `prepare` и `post`. Под блокировкой книги сервис сохраняет введённые поля и проводит документ. При доменной ошибке проведения откатывается только проведение. Повтор идентичного запроса возвращает сохранённый результат, пока версия документа не изменилась.

`CashPresetCatalog` формирует предложения по BusinessProfile на основе `config/balance/cash_posting_templates`. Общая версия и дополнение профиля покрывают листья ядра ДДС. `CashFacade::postingCategories(companyId)` отдаёт активные нетехнические статьи без детей, направление, код и подсказку по точному названию. Только системный код взноса собственника допускает предварительный выбор корреспондирующего счёта. Название не присваивает group_code. Денежные счета сопоставляются в валюте книги, при неоднозначности выбор остаётся за владельцем.

Операции вне валюты книги и одиночные платежи до даты входящего остатка счета показываются отдельным количеством. Для ввода остатка счета после старта книги и обмена валют владелец сверяет ручной документ по точному основанию из интерфейса, счету, знаку, сумме и дате. Автоматического пересчета валют нет. Внутри однодневной пары сторно и замены ДДС с совпадающими ключом запроса и хешем, соседними номерами проведения контроль отрицательного остатка общего счета выполняется после обеих строк. Отказ по недостаточному остатку повторяется после успешного движения.

`CashReconciliation` сверяет с начала книги по выбранную дату включительно: входящие из отчёта ДДС и обороты по денежным счетам, дата и строки по каждому источнику, наличие документа. При активной интеграции перед закрытием месяца нужна успешная сверка. Загрузка истории отдельным POST владельца с CSRF и проверкой снимка до 100 назначенных операций за раз, при ручных движениях или несогласованных входящих заблокирована.

Владелец управляет проводками на `/balance/cash` из настройки книги. `BalanceFacade::cashStatus(string $companyId, string $sourceId, string $actorId): ?string` даёт статус для карточки ДДС только владельцу. Из журнала переход по идентификатору источника, из разбора — к обеим сторонам перевода.

`balance_cash_sources` — связь и транзакционная очередь ДДС. Триггеры cash_transaction, cash_transaction_split и cash_transfer помечают изменённый источник. При изменении даты входящего остатка money_account повторно обрабатываются зарегистрированные движения между старой и новой датами с учётом обеих сторон перевода. Новые источники регистрируются только после включения. DispatchCashPostings на WorkerRunningEvent (async_pipeline) арендует до 50 записей на 5 минут каждые 10 секунд, PostCashMessage маршрутизируется в async_pipeline. ProcessCashPostingAction проверяет владельца, блокирует книгу и источник, сравнивает дату и строки, через BalanceLedgerService::replaceCashPosting атомарно сторнирует и заменяет документ. Ошибка правила сохраняется для разбора, отказ в доступе выключает обработку.

`BalanceBook.cashSettings` — настройки компании, ревизия и владелец, разрешивший проведение (по умолчанию выключено). CashPostingSettings проверяет manage, разрешает только денежные счета и явные назначения по типовым статьям расчётов, займов и взносов. Приоритет в пределах направления — операция, контрагент со статьёй, статья. CashPostingLines объединяет одинаковые счета, расчёт без записи. Отчёт по-прежнему читает только журнал.

JSON API раздела — `/api/balance/*` (`Controller/Api/`): права `BalanceAccess`, CSRF — заголовок `X-CSRF-Token`
с id `balance_api`, ошибки `{error: {code, message, fields?}}` с кодами `balance_not_found`, `balance_conflict`,
`balance_validation_failed`, `access_denied` (`BalanceApiSubscriber`, маршруты `api_balance_*`). Суммы — строки
минимальных единиц. `accounts`: список всех счетов с деревом статей, создание, правка, архив, возврат, удаление,
восстановление остатков. Признаки `hasPostings` и `deletable` повторяют условия `BalanceStructureService`, решение
при записи остаётся за сервисом.
`documents`: создание и правка черновика (`post: true` — сохранить и провести через `saveAndPost`), проведение
сохранённого, удаление с `version`, сторно. Отказ в проведении при сохранении — ответ 2xx со `status: draft` и причиной
в `error`: черновик уже записан. Повтор с тем же `requestKey` возвращает тот же документ. Сохранение и чтение
версии — одна транзакция `SaveBalanceDocumentAction`, остальными действиями владеет `BalanceLedgerService`.

`GET /api/balance/report?date=&compare=` (`ReportPageQuery`) — отчёт «Баланс»: остатки видимых статей и итоги на дату и на
более раннюю дату сравнения (`ReportCompareDate`: пусто — конец прошлого месяца, `none` — без сравнения, не раньше даты
отчёта — 422), обе даты одним снимком через `BalanceReportQuery`. Скрытая статья не выводится, вложенные поднимаются к
ближайшей видимой группе, суммы прежние. `drafts` — черновики с датой не позже даты отчёта. `sync` (`SyncOverview`) — только
при `manage` и начатом учёте.
`GET /api/balance/movements?from=&to=` (`MovementsPageQuery`) — «Движения» (`/balance/statement`): остатки и обороты
`LedgerQuery::statement()` группами в порядке дерева и счетами; итоги сторон и групп — по всем счетам, обороты без
зачёта. Скрытая группа отдаёт содержимое ближайшей видимой, счета скрытой статьи остаются. Счета без движений, поиск и
раскрытие — на клиенте. `GET /api/balance/{accounts,articles}/{id}/card` (`CardQuery`) — карточка: полоса за весь период,
счета статьи со вложенными и движения по 50, сверху свежие; фильтры `search`, `direction=increase|decrease`, у статьи
`account_id` (не из статьи — 404). Остаток после документа считается по всем движениям до отбора; «с каким счётом» — счета
противоположной стороны документа, одним запросом на страницу; страница за концом — последняя. Период обеих — `LedgerPeriod`:
по умолчанию с начала месяца по сегодня (Москва), неверный — 422. `/balance/compare` — перенаправление на «Движения»:
первая дата сдвигается на день вперёд.

`GET /api/balance/documents` (`JournalQuery`) — список по 50: фильтры `search`, `status`, `kind`, `source` (`cash|other`),
`from`, `to`, `account_id`, `author_id`; `counts` вкладок — по остальным фильтрам; страница за концом — последняя. `amount` —
оборот только для показа («актив, увеличение» + «пассив, уменьшение»), `null` при неравных сторонах. `cashSource` — только
при `manage`. Число запросов от числа строк не зависит.
Экраны `/balance/`, `/balance/journal`, `/balance/statement` и карточка — острова `balance-report`, `balance-journal`,
`balance-movements` и `balance-card`, состояние — в адресе; единственная запись — удаление черновика через `DELETE /api/balance/documents/{id}`.

`/balance/cash` — остров `balance-cash` («Разбор», «Правила», «Сверка»), маршрут только `GET`; `?source=`, `?through=` и
`?mode=advanced` открывают нужную вкладку. API `/api/balance/cash*`, всё — `manage`: `GET` — состояние и группы без счёта
(`CashReview`), `GET|PUT /rules` — все назначения и их пачка, `GET /operations/{id}`, `POST /assignments`, `/automation`,
`/preset/{preview,apply,undo}`, `GET /reconciliation?date=`, `POST /reconciliation/transfer`. Настройки меняет только
`CashPostingSettings::save()`: одна транзакция, `revision` не совпала — 409, ошибка любой строки — 422 с `fields` по ключам
правил, не сохраняется ничего; возвращает новую версию. Шаблон и передача сверяют `digest`. Счета вычисляет
`CashPostingRules` по операциям, которые `CashOperations` читает порциями по ключу `(occurred_at, id)`
(`CashFacade::balanceSourcesAfter()`, отдельные — `balanceSourcesByIds()`); в SQL правила не повторяются. Заранее выбран
только `suggested`; `options` — подсказка.

Экраны `/balance/accounts` и `/balance/documents/{new,id}` — React-острова `balance-accounts` и `balance-document`
(`assets/react/modules/balance/features/`), вся запись — через этот API. Прежние адреса ведут туда же:
`/balance/accounts/new` и `/{id}/edit` открывают окно счёта, `/balance/documents/{id}/reverse` — окно сторно
(`?reverse=1`). Данные документа собирает `Infrastructure/Query/DocumentPageQuery`. Форма повторяет правила
проведения только как подсказку: остаток ниже нуля предупреждает, решает сервис.

### Balance: расчёт начислений ОПиУ

`AccrualPosting` строит проводку документа ОПиУ: прибыль против счёта расчётов. Счёт строки — связанная оплата, затем
`accrual:source:<площадка>`, затем `accrual:category:<статья>`. Документ проводится целиком либо остаётся на разборе с причиной.
Счёт проведённой оплаты берётся из её проводки, ещё не проведённой — из правил. При оплате, разнесённой на разные
счета, сумма документа на счёте обязана совпасть с её частью. Если в паре «оплата — начисление» (`payments` в шаблоне) у одной
стороны правило уже есть, шаблон предлагает другой тот же счёт.
Себестоимость и статьи вне прибыли не проводятся, документы сделок — только вручную.

`balance_accrual_sources` — связь и очередь начислений. Триггеры `documents` и `document_operations` отмечают документ в той же
транзакции, новые регистрируются только при включённых начислениях и дате не раньше `accrualFrom`. `DispatchAccrualPostings`
арендует до 50 записей на 5 минут, `PostAccrualMessage` идёт в `async_pipeline`. `ProcessAccrualAction` владеет транзакцией,
порядок блокировок — права → книга → источник; создаёт, заменяет или сторнирует документ через `replaceCashPosting(origin: 'accrual')`.
Смена проводки оплаты снова ставит в очередь начисления с её `payment_id`.

Правила `accrual:*` сохраняет `CashPostingSettings::save()`, месяц начала (`accrualFrom`) — `AccrualSettings::start()`: общие с ДДС
версия, владелец и аудит в `BalanceBook.cashSettings`. Остановленные начисления возобновляются с прежнего месяца (`accrualStart`).
Шаблон профиля (`config/balance/cash_posting_templates`) сводит оплату ДДС и начисление ОПиУ одной статьи на один счёт;
`CashPresetAction` применяет их вместе и по подтверждению разрешает минус счетам расчётов (`BalanceStructureService::allowNegative()`).
Отмена шаблона убирает правила, но разрешённый минус не снимает.
Новой компании правила шаблона ставит `InstallDefaultRulesAction` по `CompanyCreatedEvent` (priority −20, после счетов, статей ДДС и
ОПиУ) в транзакции создания: автопроведение и начисления выключены, денежные счета — в рублях. Компанию с любыми `cashSettings` не
меняет. Если книгу начинают в другой валюте, `configureBook()` снимает поставленные так (`installed`) правила
денежных счетов; выбранные человеком остаются.
API: `GET /api/balance/accruals` — состояние и правила, `POST …/automation` — месяц начала или остановка, `GET|POST …/transfer` — сверка
и передача прошлых документов. Правила пишет общий `PUT /api/balance/cash/rules`.
`GET …/documents/{id}` — что стало с документом ОПиУ; его страница спрашивает Баланс из браузера, поэтому Finance от Balance не зависит.
Контрагентов площадок шаблон узнаёт по ИНН через `CounterpartyFacade::activeByInns(companyId, inns)` и предлагает исключение, без подтверждения его не пишет.
`AccrualReconciliation::report()` сверяет каждый документ ОПиУ с проводкой, `transfer()` ставит в очередь до 500 проверенных по
`digest`. При включённых начислениях неполная сверка запрещает закрытие месяца; себестоимость и ручная прибыль — только показ.
Проведённый документ закрытого месяца после смены правил или формул ОПиУ не пересчитывается; его правку отмечает очередь (`due`).
Документ `manual` без проводки закрытию не мешает: `report()` отдаёт число, влияние на прибыль и список за открытые месяцы, а закрытие
пишет число в аудит. Прежняя проводка такого документа — расхождение: её сторнирует передача на
проведение или правка документа.
Отказы из-за отрицательного остатка обеих очередей повторяет любая новая проводка (`CashPostingSettings::retryNegative()`).

### `BalanceFacade` (`src/Balance/Facade/BalanceFacade.php`)

Автономный учет: финансовые провайдеры Cash/Funds и старые ссылки не используются.
`BalanceCategoryType`: `ASSET = asset`, `PASSIVE = passive`; капитал входит в пассив.
Статьи `balance_articles`: group/article, четыре уровня без виртуальных сторон.
Отдельные `BalanceAccount` принадлежат конечным статьям; счета не уровень дерева.
На `/balance/structure/` React-остров `balance-structure` получает дерево активной компании из Twig. Только при `manage` доступны действия изменения, сортировки и архива с прежними маршрутами и CSRF.

```php
getCategoriesForCompany(string $companyId): array
getReportForCompany(string $companyId, \DateTimeImmutable $date): BalanceReport
seedDefaultStructure(string $companyId): bool
/** @return list<BalancePostingAccount> неархивные счета с неархивной цепочкой статей */
getPostingAccounts(string $companyId): array
getBookStatus(string $companyId): BalanceBookStatus
canPostFromSource(string $companyId, string $userId): bool
setAccountBalanceFromSource(string $companyId, string $actorId, string $accountId, string $counterAccountId,
    \DateTimeImmutable $date, string $targetMinor, string $currency, string $reason, string $requestKey): ?string
```

Установка остатка из внешнего источника (`setAccountBalanceFromSource`, сейчас — склады МойСклад):
без HTTP-сессии, права автора (`prepare` + `post`) читаются свежими под блокировкой
(`BalanceAccess::lockForDelegatedMutation`, повторно после блокировки книги); целевой счёт не актив, книга не начата,
валюта книги ≠ `currency`, совпадение счетов, закрытый период —
`BalanceLedgerException`, нет прав — `AccessDeniedException`. Δ = цель − остаток на дату, вторая строка —
корреспондирующий счёт (та же сторона — обратное направление, другая — то же); Δ = 0 → `null`.
Повтор с тем же `requestKey` возвращает ту же проведённую корректировку; черновик или документ другого вида под ключом — ошибка. Коммитит сам Facade (своя транзакция Баланса),
вызывающий не держит открытую транзакцию.

`BalanceReport`: `getRoots()` (каждая `BalanceRowView` имеет точный `amountMinor`),
`getCurrency()`, `isInitialized()`, `getAssetMinor()`, `getPassiveMinor()`,
`getDifferenceMinor()`. Совместимые decimal-карты: `getAssetTotals()`,
`getPassiveTotals()`, `getDifferences()`, `getTotals()` (только актив, не сумма сторон).
Дерево и суммы строятся из одного снимка. Архив/видимость не исключают остатки из итогов.

Стартовая структура новой компании: шаблон профиля бизнеса — реестр `balance.structure_templates`
(`config/services.yaml`), файлы `site/config/balance/templates/<profile>.yaml`, поле `profile` в файле;
профиль приходит из `CompanyCreatedEvent` и `CompanyOnboardingBackfillEvent`, фикстуры передают его
явно, остальные пути (ленивый сид, `seedDefaultStructure()`, `app:balance:seed-missing-structure`)
берут его через `CompanyFacade::getBusinessProfile()`; аудит сида пишет
`{template, version}`. Универсальный шаблон — тот же без `AR_MARKETPLACES` и `INV_MARKETPLACE`. Маркетплейсный шаблон
(версия 4 — 34 узла, три уровня, под продавца на маркетплейсах: деньги по видам счетов, расчёты с
маркетплейсами, склады, в т. ч. `INV_FULFILLMENT` «Склады ФФ (фулфилмент)», налоги, кредиты; `code` —
стабильный контракт статьи, порядок задаёт позиция, id в файле нет; у конечной статьи — список
`accounts: [{code, name, allow_negative}]`: типовой справочник счетов — счёт у каждой конечной статьи,
28 счетов `ACC_*` (универсальный — 24, без счетов маркетплейсов); минус разрешён у `ACC_AR_OZON`,
`ACC_AR_WB`, `ACC_RETAINED`, `ACC_INV_ADJUSTMENT` — корреспондирующий счёт оценки складов МойСклад),
читается и проверяется `BalanceStructureTemplateReader` (глубина ≤ 4, уникальные `code` статей и
отдельно счетов, `article` без `children`, `accounts` только у `article`, сторона наследуется от
родителя), статьи применяет `SeedBalanceStructureAction` (идемпотентно, только пустой компании),
справочник — `SyncStandardChartAction`: у компании со структурой под блокировкой книги добирает
недостающие по `code` конечные статьи (под существующей группой той же стороны и глубины < 4, после
предыдущей статьи шаблона; группы не воссоздаются) и счета по шаблону, которым дерево засеяно (аудит сида,
иначе текущий профиль); существующие статьи и счета, включая счёт пользователя с типовым кодом, не
меняются; нет совместимого родителя или статья в архиве — пропуск с одним warning. Однократно на версию шаблона: отметка `balance_audit_events` (book, `chart_sync`,
`{template, version, created}`) — удалённое пользователем не возвращается. Запись как у ручного создания
(нулевое `balance_account_states`, аудит `system_seed`); книга не инициализируется. Оба запускает слушатель
`Balance\EventListener\SeedBalanceStructureOnCompanyCreated` на событии
`App\Company\Event\CompanyCreatedEvent(companyId, businessProfile)` — его диспатчат оба пути создания
компании (форма `CompanyController::new` и `CreateCompanyOwnerAccountAction`) после flush внутри
транзакции.
`seedDefaultStructure()` остаётся для ручного восстановления. Компании, созданные до сида, получают
структуру лениво: `EnsureBalanceStructureAction` вызывается в `BalanceController`,
`BalanceAccountsController` и `BalanceStructureController` после проверки прав, сначала дешёвая проверка (нет статей и книга
не инициализирована), потом системный сид (`system_seed`) и справочник; у компании со структурой —
только `SyncStandardChartAction` (после отметки версии — один запрос). `BalanceFacade::ensureStandardChart()`
делает то же для чужих модулей (страница «Склады» МойСклад при финансовом доступе), коммитит сам. Бэкфилл для компаний без структуры —
`app:balance:seed-missing-structure` (`SeedMissingBalanceStructuresAction`): по умолчанию dry-run,
запись только с `--execute --expected-count=<из dry-run>`; кандидат — компания без статей и с
неинициализированной книгой; останов на первой ошибке, повторный запуск продолжает.

Сущности: `BalanceBook`, `BalanceCategory`, `BalanceAccount`, `BalanceOperation`,
`BalanceOperationLine`, `BalanceAccountState`, `BalancePeriod`, `BalanceAccessGrant`,
`BalanceAuditEvent`. Все принадлежат компании; новые таблицы и составные FK описаны
в `docs/tasks/balance-ledger/schema.md`. Legacy `balance_categories` и
`balance_category_links` остаются нетронутым техническим архивом без ORM runtime.

`BalanceLedgerService`: configureBook, saveDraft, post, reverse, deleteDraft,
prepareTargetCorrection, postTargetCorrection и rebuildCurrentStates (владелец, основание). Инициатор проверяется `BalanceAccess`.
Проведение берет company FOR SHARE перед book FOR UPDATE, проверяет свежие финансовые права,
ожидаемую версию черновика и явное подтверждение нулевого открытия. Использует точные минимальные единицы валюты,
сбалансированные изменения, защиту повторов, версии черновиков и проверку всей
последующей истории затронутых остатков и агрегатов; обычное добавление использует текущие состояния.
Восстановление состояний отдельно проверяет весь проведенный журнал и сверяет результат.
Удаленный черновик сохраняет защиту ключа запроса через индексированный audit tombstone. Проведенные данные неизменяемы;
сторно и оригинал оба участвуют в суммах. Установка остатка создает корректировку
с проверяемым снимком расчета, без автоматического изменения капитала.

`LedgerQuery`: book, articles/categories/category, accounts/account, document,
balance, statement, draftsThrough, periods, grants,
audit. Каждый запрос принимает `companyId`; суммы — строки минимальных единиц.
Обороты могут превышать диапазон отдельного BIGINT остатка и форматируются без float.
Аудит использует Pagerfanta. Карточки читает `CardQuery`. Многозапросные отчеты читают согласованный снимок.

`BalancePeriodAction`: последовательное закрытие завершенных месяцев после сверки,
переоткрытие только последнего закрытого месяца с основанием. Черновики предупреждаются,
но не влияют на суммы. Финансовые мутации и период используют единый порядок company → book, совместимый с отзывом членства и прав.
Закрытие и повторное открытие имеют разные разрешения.
`BalanceAccess`: активная компания + свежие финансовые права Company + prepare/post/manage_periods/reopen_periods;
manage — только владелец. Новые права автоматически сотрудникам не назначаются.

`CompanyFacade::listMembers(string $companyId): list<array{id:string,label:string}>`
возвращает владельца и активных участников для выбора прав. Авторизация выполняется
вызывающим контроллером; финансовых данных этот инфраструктурный контракт не передает.
`CompanyFacade::userEmails(list<string> $userIds): array<string,string>` — e-mail по id для подписи
авторов журналов изменений (в том числе ушедших участников); id берутся из журнала активной компании.

`CompanyFacade::financialAccess(string $companyId, string $userId, bool $lock = false)`
возвращает owner/read/write из актуальных членства и шаблона прав. При lock=true требует
транзакцию и берет company FOR SHARE, согласованную с существующим PESSIMISTIC_WRITE
операций изменения членства и ролей. Запросы с неверными идентификаторами закрыты.

`CompanyFacade::userHasModuleAccess(string $companyId, string $userId, Module $module, AccessLevel $level): bool`
— право пользователя на модуль без HTTP-сессии (фоновые задачи от имени пользователя): владелец или
активный участник через `ModuleAccessResolver::allowsForCompany`. Неверные/чужие ID → false.

> **Остальные Facade** добавлять сюда по мере реализации модулей.

## Модуль BankSync

### BankSync → Cash: загрузка выписки

- `BankSync` хранит подключения (`bank_sync_connection`: `company_id`, `bank_code`, `base_url`, учётные данные только шифротекстом `credentials_encrypted` + `credentials_key_version`; внутри — JSON с `type`: `static_token` `{token}` или `oauth2` `{access_token, refresh_token, access_expires_at}`, `Infrastructure\Security\BankCredentialsCodec`; `status` — `active` / `needs_reauth` / `revoked` / `disabled` + `status_reason`, `status_changed_at`, CHECK в миграции; `external_subject` — `sub` пользователя банка из `id_token`, без персональных данных, новый вход его заменяет и обнуляет `consent_expires_at`; `consent_expires_at` (DATE) — срок согласия по ночной сверке) счета банка (`bank_sync_account`, раздел ниже) и курсоры счетов (`bank_sync_import_cursor`, unique `(company_id, bank_code, account_number)`, последний загруженный день). FK на `companies` с `ON DELETE CASCADE` — только в миграции.
- Адаптер банка — `Domain\BankProviderInterface` (тег `bank_sync.provider`, выбор по `BankCode` в `Infrastructure\Bank\BankProviderRegistry`): `listAccounts()` и `fetchStatementDay()` (все страницы дня) отдают DTO `Application\DTO\*`; формат банка дальше адаптера не выходит. Альфа: `GET {base}/api/jp/open-banking/v3.0/aisp-le/accounts` (`Data.Account[]`: первый номер `RU.CBR.BBAN`, БИК из `Servicer`, `status` `Enabled` → разрешён; повтор номера — один счёт; счёт без номера или валюты — пропуск с агрегированным `warning`; `Meta.totalPages` > 1 — `BankApiRequestFailedException`, параметра страницы у метода нет), `GET {base}/api/jp/v1/statement/transactions` (`accountNumber`, `statementDate`, `page`; следующая страница — `_links` rel `next`), ключ операции — `uuid`; `RUR` → `RUB`. Обороты дня — `AlfaApiClient::getSummary()` (`GET {base}/api/jp/v1/statement/summary`, `accountNumber`, `statementDate`) → `AlfaStatementMapper::mapSummary()` → `AlfaStatementSummary` (остатки со знаком, обороты без знака, число операций; `isConsistent()` — входящий + приход − расход = исходящий; нет поля — `BankApiRequestFailedException`); пока используется только проверкой песочницы, хранения нет. `X-TraceId` ответов собирает `AlfaTraceIdRecorder` (последние 50, сброс между сообщениями). В лог запроса — метод, путь без query, статус, время, `X-TraceId`; тело и номер счёта — нет. 408/429/5xx/сеть — `BankApiUnavailableException`, прочие отказы и нечитаемый ответ — `BankApiRequestFailedException`.
- Канал Альфы — двусторонний TLS (минимум 1.2) на всех путях хоста, включая token endpoint: `AlfaApiClient` получает отдельный ленивый сервис `bank_sync.alfa.http_client` (`Infrastructure\Bank\Alfa\AlfaHttpClientFactory`, `HttpClient::create()` вне профайлера), общий `http_client` и клиенты других модулей сертификата не получают. `AlfaTlsConfig`: клиентский сертификат и ключ PEM — файлы вне git, пути и пароль ключа — `ALFA_TLS_CERT_PATH`, `ALFA_TLS_KEY_PATH`, `ALFA_TLS_KEY_PASSPHRASE` (`default::` — переменной может не быть); CA серверов — только УЦ Минцифры из `config/bank_sync/alfa/ca-bundle.pem` (`cafile` + `capath` на ту же папку, системное хранилище не используется). Конфигурация проверяется при первом запросе (заданы, читаются, ключ открывается паролем и подходит к сертификату), иначе `BankChannelNotConfiguredException` с именем переменной — без путей и пароля; в Handler — один `error` и `UnrecoverableMessageHandlingException`. Проверка API песочницы — `bank-sync:alfa:sandbox-check` (только чтение, только `active`-подключение к песочнице, токен не обновляет: счета, день дважды — стабильность `uuid`/`transactionId`, обороты; `--save-fixtures` — ответы через `AlfaFixtureAnonymizer`; `docs/tasks/bank-sync/alfa-demo.md`). На проде сертификаты — `${SERVER_DIR}/shared/alfa` → `/app/var/secrets/alfa` только для чтения (php-fpm, php-cli, воркер `async_sync`, scheduler), `ALFA_TLS_*` и `ALFA_SANDBOX_*` — секреты деплоя. Проверка канала вручную — `bank-sync:alfa:channel-probe --target=sandbox|production` (ответ банка без токена — TLS пройден); сроки — ночной гейт `bank-sync:alfa:certificates-check` (раздел «Cron-задачи»); замена сертификата — `docs/tasks/bank-sync/alfa-demo.md`.
- Статусы (`Enum\BankConnectionStatus`, переходы — методы `BankConnection`): загружается только `active` (`canSync()`); `markNeedsReauth()` — банк отверг токен или refresh; `markRevoked()` — доступ отозван, в `active` только через `reauthorize()` (новый вход/токен); `disable()`/`enable()` — флажок пользователя, `enable()` только из `disabled`. Недопустимый переход — `BankConnectionStatusTransitionException`.
- Вход по OAuth 2.0 (Authorization Code + PKCE S256) — `Domain\OAuth\BankAuthorizationProviderInterface` (тег `bank_sync.authorization_provider`, `Infrastructure\OAuth\BankAuthorizationProviderRegistry`; адреса, scope, пара приложения — у реализации банка, общий POST token endpoint — `Infrastructure\OAuth\OAuthTokenEndpointClient`: 400/401 → `BankAuthorizationRejectedException`, 408/429/5xx/сеть → `BankApiUnavailableException`, прочее → `BankApiRequestFailedException`; тела запроса и ответа не логируются). `POST /bank-connections/oauth/start` (CSRF, `FINANCE_WRITE`; новое подключение или `connection_id` для переподключения) → `StartBankAuthorizationAction`: `state` (UUID v4) + `code_verifier` + ID подключения (новый UUID v7) в сессии (`AuthorizationSessionStore`, 10 минут, одноразово) → редирект в банк. `GET /bank-connections/oauth/callback` → `CompleteBankAuthorizationAction`: `state` забирается из сессии, проверяются срок и активная компания, `state` отмечается одноразово в Redis (`AuthorizationStateClaims`, `SET NX`: сессии в Redis без блокировки, параллельный callback с тем же `state` — отказ), затем под сессионной `BankConnectionTokenLock::acquire()` (до 10 с, иначе `BankConnectionBusyException` → flash): сверка среды существующего подключения (`base_url` сменили после старта — отказ `connection_changed` до обмена) → обмен кода (HTTP вне транзакции) → `wrapInTransaction()` → перечитанное `reauthorize()` того же подключения или новое с ID из `state` → снятие блокировки. Блокировка от обмена до commit: при двух параллельных повторных входах сохраняется последняя выданная банком пара. `state` хранит и `nonce` (`bin2hex(random_bytes(16))`); обмен кода возвращает `AuthorizationGrant` (токены + `sub`), `sub` пишется в `external_subject`. Провайдер перечисляет настроенные среды (`environments()`); кнопка входа и «Переподключить» — только в настроенной среде, ненастроенная — `BankAuthorizationNotConfiguredException` (flash «пока не подключён»; в callback — один `error`). Песочница — только для `ROLE_ADMIN` (`OAuthStartController::SANDBOX_ROLE`): кнопка скрыта, старт и переподключение (среда — из подключения) и callback с `state` песочницы у остальных — `BankEnvironmentNotAllowedException` → 403, в callback — до обмена кода.
- Альфа — `Infrastructure\Bank\Alfa\AlfaAuthorizationProvider` (Alfa ID, OIDC): своя пара приложения на среду — `ALFA_{SANDBOX,PROD}_CLIENT_ID`, `_CLIENT_SECRET`, `_ID_SIGNING_CERT_PATH` (`AlfaIdConfig`, `default::`; не задана любая из трёх — среда не настроена); authorize — `id-sandbox.alfabank.ru` / `id.alfabank.ru` `/oidc/authorize`, scope `openid transactions obru_accounts_le`; token, revoke и client-consents — `{base_url}/oidc/…` по mTLS через `bank_sync.alfa.token_endpoint_client`. Ответ без `id_token` или непрошедший `Infrastructure\OAuth\IdTokenVerifier` (только RS256; подпись — любым непросроченным сертификатом из файла, JWKS у банка нет; `iss` из списка среды, `aud`/`azp` = `client_id`, `exp`/`iat` ±60 с, `nonce`, `sub`) — `BankIdTokenInvalidException` с причиной, один `error`, подключение не создаётся. `invalid_client`/`unauthorized_client` token endpoint — `BankApiRequestFailedException` (наша настройка), не отказ клиента.
- Статический токен вводится формой только у банков с `BankCode::supportsStaticToken()` (у Альфы — нет: `/bank-connections/new` без таких банков — 404); у подключения по входу форма меняет только флажок «Активно», токен или среда — `BankStaticTokenNotSupportedException`.
- Удаление (`DeleteBankConnectionAction`): под `BankConnectionTokenLock` (10 с, иначе `BankConnectionBusyException`) на перечитанной строке — отзыв refresh в банке (`revoke()`, RFC 7009; сбой, нерасшифровываемые учётные данные или ненастроенная среда — `warning`, удаление продолжается) → `wrapInTransaction()`: блокировка каталога подключения (`BankAccountCatalog::lockConnection()`, та же advisory, что у загрузки, — до чтения списка счетов), `FOR UPDATE` счетов банка подключения, `CashFacade::clearBankApiStatementSource()` их денежных счетов в порядке id, `remove()` подключения (счета банка — FK `ON DELETE CASCADE`). Каталог после своей блокировки проверяет, что подключение ещё есть, иначе счетов не создаёт.
- Сроки согласий — `bank-sync:alfa:consents-sync` (cron 07:52, раздел «Cron-задачи»): по каждой настроенной среде с подключениями, у которых известен `sub`, все согласия приложения (токен Client Credentials, страницы по 1000; пустая или неполная страница раньше `totalCount` — отказ, ничего не меняется) — HTTP до записи в БД; `Domain\Consent\ConsentExpiryPolicy`: ближайший срок действующего согласия → `consent_expires_at` (новый срок — под блокировкой токенов, если учётные данные не сменились за время запроса; ≤ 30 дней — предупреждение в списке подключений и «Переподключить»); все неактивны или истекли → `revoked` (`consent_expired`) под блокировкой токенов, если учётные данные не сменились; банк о `sub` не знает — без изменений.
- Транзакциями загрузки владеет `MessageHandler\SyncBankConnectionHandler` (`SyncBankConnectionMessage` → `async_sync`; ставят `bank-sync:enqueue --bank=alfa` и кнопка «Запустить импорт сейчас» — только `active`):
  0. OAuth-access истекает в ближайшие 5 минут (`Application\OAuthTokenRefresher`) → сессионная `BankConnectionTokenLock::acquire()` (ждёт до 30 с, иначе `BankConnectionBusyException` и ретрай) → `refresh()` подключения из БД → обновление у банка (HTTP вне транзакции) → `flush()` сразу → снятие блокировки. Отказ обновления → `needs_reauth` (`refresh_rejected`) там же под блокировкой, одно `warning`, сообщение завершается без ретрая и без `error`;
  1. `CashFacade::startStatementImportLog()` → `flush()` (журнал `bank:alfa` и его lease);
  2. счета банка (HTTP) → `wrapInTransaction()`: `Application\BankAccountCatalog::synchronize()` под `pg_advisory_xact_lock(hashtext('bank_sync_account_catalog'), hashtext(connectionId))` — новые счета создаются непривязанными, известные обновляются, пропавшие из ответа помечаются `present_in_bank = false` (привязка и курсор сохраняются). Грузится только привязанный, разрешённый в банке и присутствующий в ответе счёт (`BankAccount::isLoadable()`); остальные — `info` и счётчик `accounts_not_loaded`. Денежный счёт привязки — `CashFacade::getStatementImportAccount()`: неактивен или валюта не совпала — пропуск с `warning`. Затем `tryLockAccountForStatementImport()` (сессионная `CashImportAccountLock`, общая с файлом и 1С; занято — пропуск с `warning`);
  3. каждый день от «курсор − 1» (первый раз — 7 дней назад) по сегодня: страницы дня по HTTP вне транзакции → `wrapInTransaction()`: `BankAccountRepository::lockLoadableMoneyAccountId()` (`FOR UPDATE` строки счёта банка — привязка, отвязка и удаление ждут commit дня; привязка сменилась или счёт перестал грузиться — день не пишется, курсор не двигается, счёт останавливается с `info`) → `CashFacade::importBankStatementDay()` + сдвиг курсора;
  4. `finishStatementImportLog()` → `flush()`. При сбое журнал закрывается с ошибкой, если EM открыт, иначе только снимается lease (`abandonStatementImportLog()`, журнал закроет `app:cash:close-open-import-logs`).
- `importBankStatementDay()` (`Cash\Application\ImportBankStatementDayAction`) работает только внутри транзакции вызывающего (иначе `StatementImportOutsideTransactionException`): строки → `CashTransaction` (UUID v7, `import_source` = код банка, `external_id` = ключ операции, системный проект и ЦФО), дубли — одним запросом по пачке, включая удалённые пользователем строки (их держит `uniq_cashflow_import`), и внутри дня; строка не в валюте счёта — ошибка в результате, не создаётся; новая строка раньше `financeLockBefore` компании не создаётся и считается в `closedPeriod` (1С — код `closed_period`, BankSync — ошибки журнала, курсор идёт дальше), уже загруженная остаётся дублем. Затем `flush()` и пересчёт `money_account_daily_balance` от первого дня строк по сегодня.
- Учётные данные и статус подключения меняются только под `BankConnectionTokenLock` на перечитанной строке: обновление и `needs_reauth` в Handler, callback входа, `SaveBankConnectionAction` (изменение существующего; занято — ошибка формы).
- 403 API данных — у токена нет нужных прав: `needs_reauth` (`insufficient_scope`) по тому же правилу, без обновления и без `error`.
- 401 API данных: статический токен → `needs_reauth` (`token_rejected`), если в строке всё ещё отвергнутые учётные данные (иначе их уже заменили — без смены статуса); OAuth → обновление под блокировкой с отвергнутым access (если его уже заменил другой процесс — без запроса к банку) и один повтор загрузки в этом же сообщении (не ретраем транспорта: у него нет счётчика); 401 и на повторе → `needs_reauth` (`token_rejected`) по тому же правилу, отказ обновления → `needs_reauth` (`refresh_rejected`).
- Порядок блокировок: блокировка токенов подключения (сессионная, снимается до загрузки) → блокировка каталога подключения (транзакционная) → строки `bank_sync_account` (в порядке номера) → строки `money_account` (в порядке id) → блокировка импорта счёта (сессионная) → транзакция дня (строка счёта банка → блокировка пересчёта остатков счёта).
- Повторы: временный сбой банка — исходное исключение, повтор по `retry_strategy` транспорта (день повторится с курсора); отказ банка (кроме 401), нет подключения, неизвестный банк, нерасшифровываемые учётные данные — `UnrecoverableMessageHandlingException` и `error`. Номер счёта и строки выписки в `warning`/`error` не пишутся.
- Счета банка и привязка (`bank_sync_account`, `Entity\BankAccount`): unique `(company_id, connection_id, account_number)`; `money_account_id` — денежный счёт, куда грузится выписка (null — «не привязан»), частичный unique `(company_id, money_account_id) WHERE money_account_id IS NOT NULL` — один денежный счёт получает выписку из одного счёта банка; FK на компанию и подключение — `CASCADE`, на `money_account` — `SET NULL`; FK и частичный unique — только в миграции. Подбор по номеру не загружает: совпадение цифр с номером денежного счёта — только выбранный по умолчанию вариант формы (`Application\BankAccountLinkChoices`). Привязывает `LinkBankAccountAction` (денежный счёт активен и в валюте счёта банка — иначе `MoneyAccountNotLinkableException`; занят другим счётом банка — `MoneyAccountAlreadyLinkedException`, в т. ч. по `UniqueConstraintViolation` после rollback; повтор той же привязки — без изменений), отвязывает `UnlinkBankAccountAction`; обе в `wrapInTransaction()` перечитывают строку счёта банка под `FOR UPDATE` (`BankAccountRepository::lockOneByIdAndCompanyId()`; строку удалили — `BankAccountNotFoundException` без изменений Cash) и в той же транзакции ставят или снимают признак Cash `money_account.bank_api_source` (код банка) через `CashFacade`.
- Cash не зависит от BankSync (`ModuleBoundaryRules::test_cash_does_not_depend_on_bank_sync`). UI — `/bank-connections/` (маршруты `bank_sync_connection_*`, модуль доступа FINANCE, запись — `FINANCE_WRITE`); счета подключения — `GET /bank-connections/{id}/accounts` (`bank_sync_connection_accounts`, чтение FINANCE), привязка и отвязка — `POST …/accounts/{accountId}/link|unlink` (`bank_sync_account_link`/`_unlink`, `FINANCE_WRITE`, CSRF; счёт банка чужой компании или другого подключения — 404). В списке подключений — число непривязанных счетов, присутствующих в ответе банка.

## Модуль Billing

### Billing: тарифы и оплаченный период (`billing_*`)

План задачи — `docs/tasks/billing/TASK.md`. Есть ядро, админка, страница
клиента, пробный период, напоминания, режим «только чтение» за флагом и
онлайн-оплата через ЮKassa (этапы 1–5; без ключей магазина оплата скрыта),
смена тарифа при действующем периоде (этап 6), доделки админки и журнала
(этап 7).
Всем кабинетам, существовавшим на 01.11.2026, назначен «Друг»
(`Version20261101230000`).

- `Tariff` (`billing_tariffs`): `TariffCode` (`start`, `base`, `pro` —
  публичные; `friend`, `support`, `outsourcer` — скрытые), `isPublic`,
  `isPerpetual` (только `friend`), `isActive`, `sortOrder`. Справочник засеян
  миграцией `Version20261101210000`; строк из кода не создаётся. `features` —
  функции тарифа (`TariffFeature`: `cash_category_ai_check` — ИИ-перепроверка
  статей ДДС), по умолчанию ни одной.
- `TariffPrice` (`billing_tariff_prices`): цена публичного тарифа за 1/3/6/12
  мес готовой суммой в копейках; unique `(tariff_id, months)`.
- `CompanySubscription` (`billing_company_subscriptions`): одна на компанию
  (unique `company_id`); `paidFrom` — начало непрерывно оплаченного отрезка,
  `paidUntil` — «оплачено по» включительно, `NULL` у бессрочного тарифа;
  `isTrial` — пробный период (всегда с `paidUntil`, CHECK), снимается первой
  оплатой и назначением тарифа. Запланированный переход (понижение) —
  `nextTariff`/`nextTariffFrom` (оба или ни одного, `paid_from <
  next_tariff_from <= paid_until`, CHECK): с этой даты действует `nextTariff`.
  Действующий на дату тариф — `tariffOn($day)`, начало его отрезка —
  `paidFromOn($day)`; `getTariff()` — сохранённый, без перехода. Наступивший
  переход переносится в `tariff` при следующей оплате; назначение тарифа и
  новый период переход снимают.
- `BillingPayment` (`billing_payments`): неизменяемый журнал (FK на
  `companies` — `ON DELETE RESTRICT`, как у `billing_checkouts`: компания с
  оплатами не удаляется, журнал не стирается; `company_delete` в этом случае
  упадёт на FK — как уже падает на кассе и статьях, созданных онбордингом); `id` — ключ
  повтора от вызывающего; unique `(source, external_id)`; уплаченная сумма,
  срок и период фиксируются в записи; `carriedDays`/`carriedKopecks` — дни,
  добавленные к периоду за остаток прежнего тарифа, и этот остаток в копейках
  (только повышение, иначе 0).
- План оплаты — `PaymentPlanner` (domain, `PaymentPlanResolver` подставляет
  справочник цен и журнал оплат; одни правила у зачисления, старта онлайн-оплаты
  и подсказки на `/company/price`): подписки нет, истекла или бессрочная —
  `new_period`; тот же тариф, пробный период или оплата запланированного —
  `renewal`; другой публичный тариф при действующем периоде: дороже (цена за
  1 мес) — `upgrade` (с дня зачисления на N мес + дни за остаток, тариф сразу),
  дешевле — `downgrade` (с `paidUntil + 1`, переход запланирован). Остаток —
  по оплатам действующего тарифа в его текущем отрезке с непрошедшим периодом
  и без `superseded_by_payment_id`: `(сумма + carriedKopecks) ×
  неиспользованные дни / дни периода`; дни = остаток × дни нового срока / цена
  нового тарифа за этот срок по справочнику (не уплаченная сумма), вниз до
  целого. Зачисленное повышение помечает учтённые оплаты
  `superseded_by_payment_id` — второй раз их остаток не переносится.
  Отказ (`TariffChangeNotSupportedException`, смена — «Назначить тариф»):
  скрытый тариф, равная цена, другой тариф при запланированном переходе,
  оплаты не покрывают ровно дни до `paidUntil` без разрывов и пересечений
  (период назначен без оплаты или правлен вручную), оплата получена в
  более ранний день (МСК), чем уже зачисленная
  оплата другого тарифа (уведомления не по порядку; по дням — счёт вводится
  датой). Повтор (`paymentId`/`externalId`) ищется до
  этих проверок и возвращает исходную оплату. Онлайн: пока есть
  незавершённая попытка другого тарифа (со ссылкой или без) моложе
  `StartCheckoutAction::OPEN_CHECKOUT_HOURS` (1 ч), новая не создаётся и
  повтор попытки без ссылки отклоняется; попытка без ссылки старше 1 ч ссылку
  не получает (новая форма); проверка и запись — под
  `pg_advisory_xact_lock(billing_checkout:{companyId})`. Окно — от создания
  попытки: `updated_at` двигает cron-сверка. Окно эвристическое: ссылка,
  оплаченная после него вместе с другим тарифом, уйдёт в `failed_to_apply`.
- Период «от даты оплаты» — `PaidPeriodCalculator`: день зачисления по Москве;
  оплата до окончания продолжает с `paidUntil + 1`, после — с дня зачисления;
  конец = начало + N мес − 1 день, нет числа в целевом месяце — его последний
  день. Даты-колонки читаются по `Y-m-d` без перевода зоны.
- Пробный период — `StartTrialAction` (`TRIAL_TARIFF` = «База»,
  `TRIAL_DAYS` = 14, считая день начала по Москве): listener
  `CompanyCreatedEvent` и `CompanyOnboardingBackfillEvent` (пункт
  `billing_trial`). Не точка входа: только `persist()` под той же
  advisory-блокировкой, коммитит транзакция создания компании или backfill;
  подписка есть — ничего. Один на владельца: у владельца есть другой кабинет
  с подпиской (`CompanyFacade::ownedCompanyIds`) — новый кабинет остаётся без
  тарифа, его назначает админ. Тариф пробного отсутствует или отключён —
  `error`, без пробного, создание компании не ломается. Оплата во время
  пробного — любой платный тариф, период от конца пробного (`renewal`):
  `paidFrom` до конца пробного лежит в будущем, тариф уже платный.
- Статус — `SubscriptionAccessPolicy` (не хранится): `active` (оплачено или
  бессрочный) → `grace` (`GRACE_DAYS` = 5 после `paidUntil`) → `read_only`;
  `none` — подписки нет.
- `BillingFacadeInterface::accessFor(string $companyId, DateTimeImmutable
  $now): BillingAccessDTO` — статус, код и название действующего на дату
  тарифа, `paidUntil`, дней до окончания, `trial`, последний день льготного периода
  `graceUntil` при статусе `grace`, запланированный переход
  (`nextTariffName`, `nextTariffFrom`); `accessForCompanies(list<string> $companyIds, $now):
  array<string, BillingAccessDTO>` — то же для списка кабинетов одним запросом
  (страница «Пользователи» в админке); `hasFeature(string $companyId, TariffFeature
  $feature, $now): bool` — тариф действует (`active`/`grace`) и функция в него входит.
- Админка, настройки тарифов: `/admin/billing/tariffs` — какие функции входят в каждый
  действующий тариф (`SaveTariffFeaturesAction`, точка входа).
- Админка: `/admin/billing/companies/{companyId}` (`src/Billing/Controller/Admin/`,
  exempt в `ModuleAccessMap`, гейт — firewall `admin` + `ROLE_ADMIN`) — тариф,
  статус, назначение тарифа, отметка оплаты по счёту, история оплат; плашка
  тарифа со ссылкой — в строке кабинета на `/admin/users`. Назначение тарифа
  с окончанием раньше последнего оплаченного дня (`MAX(period_until)`
  журнала) — только с флажком `confirm_shorten` (проверка до транзакции и под
  блокировкой). Отмена запланированного перехода —
  `CancelScheduledTariffAction` (POST `…/next-tariff/cancel`, точка входа, та
  же блокировка компании; до `paidUntil` остаётся текущий тариф): осознанная
  уступка администратора — дни, оплаченные дешёвым тарифом, клиент получает
  на текущем; журнал с подпиской после этого расходится, поэтому повышение до
  `paidUntil` онлайн отклоняется («изменён вручную») и делается назначением.
  Граница сокращения — последний оплаченный день журнала без перенесённых в
  повышение оплат, но не позже текущего `paidUntil`.
- Клиент: `/company/price` (`company_price_index`,
  `src/Billing/Controller/Client/`, exempt в `ModuleAccessMap` — любому
  участнику) — тариф и статус, цены публичных тарифов за 1/3/6/12 мес, «как
  оплатить» (`APP_MAIL_REPLY_TO`); история оплат — только владельцу.
  Баннер `billing/_partials/expiry_notice.html.twig` в обоих layout'ах через
  Twig-функцию `billing_notice()` (`ExpiryNotice`): за 7 дней до «оплачено
  по» и в сам этот день (`daysLeft` ≤ 8), в льготные дни и в «только чтение»;
  истёкший пробный — свои тексты.
- Режим «только чтение»: `ReadOnlyModeSubscriber` (`KernelEvents::CONTROLLER`,
  main-request, firewall `main`) отклоняет `POST`/`PUT`/`PATCH`/`DELETE`
  кабинета в статусе `read_only` (`ReadOnlyRule`; `grace` и `none` не
  ограничиваются). Статус — у компании, которую меняет запрос: из пути
  (`{companyId}`, `ReadOnlyRule::COMPANY_ID_ROUTES`) при доступе
  пользователя, иначе активной. Приоритет −8 — после `ModuleAccessSubscriber`
  и `#[IsGranted]`. Белый список — `ReadOnlyRule::ALLOWED_ROUTES` (вход/выход,
  пароль, тема, переключение/создание/удаление компании, приглашение, отзыв
  доступа, пересчёт и предпросмотр отчётов). Ответ: HTML — 303 на
  `/company/price` с flash; JSON/XHR/`/api/` — 403
  `{"error":{"code":"billing_read_only","message"},"message"}`. Флаг `BILLING_READ_ONLY_ENFORCED`
  (по умолчанию `false`; в `.env.test` — `true`): выключен — только `info`
  «заблокировал бы». Внешнее API (`/api/external/v1`), админка и фоновые
  загрузки не ограничиваются.
- Напоминания: `app:billing:expiry-reminders` (cron 10:00) →
  `ScheduleExpiryRemindersAction`: оплаченный период — за 7/3/1/0 дней,
  пробный — за 3/0; уже отправленные пропускает, сбой постановки — ERROR,
  лечится повторным запуском. `SendBillingExpiryReminderMessage` →
  `async_sync`; handler пропускает, если «оплачено по» изменилось, и перед
  SMTP застолбляет строку `billing_expiry_reminders` (unique `(company_id,
  paid_until, days_before)`): повторная доставка и двойная постановка второго
  письма не дают; сбой SMTP снимает отметку и уходит в retry. Письмо —
  владельцу кабинета. В письме нет названия
  компании и ссылок (адрес нового кабинета не подтверждён; у воркера нет
  базового URL).
- Запись: `RegisterPaymentAction` — точка входа, коммитит сама одним
  `wrapInTransaction()` под `pg_advisory_xact_lock(hashtextextended(
  'billing_subscription:'||companyId, 0))`; повтор по `id` или по `external_id`
  в компании при любом `source` (ручная отметка онлайн-платежа и
  автозачисление — одни деньги) возвращает исходную оплату; `UniqueConstraintViolation` —
  поиск DBAL после rollback. Оплата другого тарифа при действующем платном
  периоде — `TariffChangeNotSupportedException`; бессрочный и отключённый
  тарифы не оплачиваются. `AssignTariffAction` — назначение тарифа
  администратором (бессрочный — без даты окончания, остальные — с периодом),
  коммитит сам под той же блокировкой. Ввод обоих Action и правила тарифа
  (смена при действующем периоде, снятие «Друга» без
  `RegisterPaymentCommand::$confirmLeavePerpetual` →
  `PerpetualTariffChangeNotConfirmedException`) проверяются до транзакции,
  чтобы EM вызывающего оставался открытым, и повторно под блокировкой —
  против гонки (тогда исключение закрывает EM). Сумма ≤ `INT` колонки.
- Онлайн-оплата ЮKassa (`docs/tasks/billing/yookassa-setup.md`):
  `YooKassaConfig` — `YOOKASSA_SHOP_ID`, `YOOKASSA_SECRET_KEY` (пусто —
  выключено: кнопки нет, cron выходит сразу, проверка платежа не ходит в
  ЮKassa), `YOOKASSA_RECEIPT_VAT_CODE` (чек 54-ФЗ; пусто — без чека).
  `YooKassaClient` (`Infrastructure/YooKassa`, HTTP-клиент
  `billing.yookassa.http_client` без профайлера): `POST /v3/payments`
  (`capture: true`, redirect, `Idempotence-Key`, metadata `checkout_id`,
  `company_id`) и `GET /v3/payments/{id}`; 202/408/429/5xx/сеть —
  `YooKassaUnavailableException`, прочие отказы и нечитаемый ответ —
  `YooKassaRequestFailedException`. В лог — без тела, ключей и ID платежа в
  адресе.
- `BillingCheckout` (`billing_checkouts`): попытка онлайн-оплаты; `id` —
  скрытый UUIDv7 формы (каноническая запись), он же `Idempotence-Key` и ID
  будущей `BillingPayment`; сумма — из справочника при создании; статус
  `pending` → `succeeded` / `canceled` / `failed_to_apply` (переходы — DBAL
  `UPDATE … WHERE status = 'pending'` в `ApplyYooKassaPaymentAction`);
  `updated_at` — время последней проверки; unique `provider_payment_id`.
- `StartCheckoutAction` — точка входа (`POST /company/price/checkout`,
  `company_price_checkout`, только владелец, CSRF; в белом списке
  «только чтение»): проверки до денег (публичный тариф с ценой за срок, не
  бессрочный тариф у кабинета, без смены тарифа при действующем платном
  периоде; ID формы не занят оплатой или попыткой) → `flush` попытки → HTTP
  вне транзакции → `flush` ссылки. Повтор той же формы — та же ссылка; с
  другим тарифом или сроком — отказ «форма устарела»; упавшая ЮKassa
  оставляет попытку без ссылки, повтор проверяет правила заново и проходит с
  тем же ключом. Страница тарифа — `Cache-Control: no-store`.
- `ApplyYooKassaPaymentAction` — точка входа; статус попытки читается из БД;
  истина — `GET` платежа. Фазы: `RegisterPaymentAction` (`source =
  yookassa`, `externalId` — ID платежа, `paymentId` — ID попытки,
  `receivedAt` — `captured_at` по Москве) → отметка `succeeded`; оплата с ID
  попытки или с ID платежа в номере уже есть (сбой между фазами, ручная
  отметка администратором) — сразу отметка, без повторных правил тарифа. `canceled` → `canceled`; `pending` — только время проверки.
  Сумма или валюта не совпали, доменный отказ зачисления, metadata не
  совпала, платежа нет в магазине (404) — `failed_to_apply` + `error`.
  Админка кабинета показывает `failed_to_apply` и `pending` с платежом
  старше суток, пока оплату с ID платежа ЮKassa в номере не отметят
  вручную. Вызовы: `ApplyYooKassaPaymentMessage` → `async_sync` (из
  уведомления `POST /billing/yookassa/webhook` — `#[PublicAccess]`,
  `PUBLIC_ACCESS` в `access_control`, тело не доверяется; в очередь — только
  ID незавершённой попытки, остальное — 200 без действий, не-JSON — 400; и
  из cron `app:billing:yookassa-sync` каждые 10 мин — `pending` со ссылкой
  старше 5 мин без ограничения возраста, давно не проверенные первыми, до
  200); синхронно — при возврате на `/company/price?checkout={id}`.
  Handler: недоступность ЮKassa — обычное исключение (повторы по
  `retry_strategy`), отказ — `Unrecoverable`.

## Модуль Budget

В options разреза BudgetPairResolver передаёт projectPath от корня до проекта включительно (id и name). Доступность задают только активные пары.

### Budget: варианты бюджета ОПиУ и плановые суммы (`budget_*`)

План задачи — `docs/tasks/pl-budget/TASK.md`, UI — `ui-ux.md`. `BudgetFacade::plannedCategoryIds` отдаёт Finance только идентификаторы статей с планом за период активной компании. Доступ — модуль FINANCE (`ModuleAccessMap` `App\Budget\`), запись — `ModuleAccess::FINANCE_WRITE`.

- `BudgetVersion` (`budget_versions`): вариант на календарный год (2000–2100),
  `BudgetVersionStatus` `draft` / `approved` / `archived`, `copiedFromId` —
  справочная ссылка без FK. Переходы — `BudgetVersionStatus::allowsTransitionTo()`:
  черновик ↔ утверждён, черновик ↔ архив; утверждённый в архив — только через
  черновик. Редактируется только черновик. Один утверждённый вариант на
  `(company_id, year)` — частичный unique `uniq_budget_versions_approved_year`.
- `BudgetLine` (`budget_lines`): ячейка «вариант × статья ОПиУ × месяц (1-е
  число) × проект × ЦФО» — unique `uniq_budget_lines_cell`; `amount`
  `NUMERIC(18,2)` строкой в знаке значения отчёта ОПиУ (доход − расход, как
  `PLDailyTotalFactsProvider`); `BudgetLineSource` `manual` / `sales_plan`
  (снимок плана продаж — после MVP) / `rule` (считает правило, вручную не
  пишется); `comment` до 500 символов. Статья, проект и
  ЦФО — строки без FK: удаление статьи в Finance не падает на плане. Строка
  нулевой суммы без комментария не хранится.
- `BudgetRule` (`budget_rules`): правило «X % от строки-базы» статьи в паре
  варианта — unique `uniq_budget_rules_target` (вариант × статья × проект × ЦФО),
  `base_category_id` (лист или итог дерева ОПиУ, денежный), `percent`
  `NUMERIC(6,2)` 0 < X ≤ 1000. Пишется DBAL под блокировкой варианта.
- FK `company_id` → `companies` ON DELETE CASCADE у всех таблиц, строки и правила →
  вариант ON DELETE CASCADE (`BudgetSchemaExtension`).
- Actions (каждое — точка входа, коммитит само):
  - `CreateBudgetVersionAction(CreateBudgetVersionCommand)` — пустой черновик на
    год или копия варианта своей компании (год исходника, строки с новыми
    UUIDv7, одна транзакция). `versionId` задаёт вызывающий — повтор
    возвращает существующий вариант.
  - `CreateBudgetVersionFromFactAction(CreateBudgetVersionFromFactCommand)` →
    `BudgetFactFillResult` — «Заполнить из факта {год−1}»: черновик года и в
    каждой активной паре факт ОПиУ того же месяца прошлого года по всем листьям
    (`BudgetFillPlanner`, помощник `last_year_fact`, вариант A для «Общего»),
    одна транзакция, запись под блокировкой варианта. Повтор с тем же
    `versionId` — `created = false`, ничего не пишет.
  - `ChangeBudgetVersionStatusAction(ChangeBudgetVersionStatusCommand)` —
    утвердить / вернуть в черновик / архивировать / восстановить. Утверждение и
    возврат утверждённого — только владелец компании (`CompanyFacade::isOwner`),
    иначе `BudgetApprovalForbiddenException`; второй утверждённый на год —
    `BudgetYearAlreadyApprovedException`. Повтор с тем же статусом — без
    изменений.
  - `RenameBudgetVersionAction(RenameBudgetVersionCommand)` → итоговое название —
    переименовать черновик (≤ 120 символов, пробелы по краям срезаются); статус
    перечитывается под блокировкой варианта, не черновик —
    `BudgetVersionNotEditableException`. Повтор с тем же названием — без изменений.
  - `SaveBudgetLinesAction(SaveBudgetLinesCommand)` — пачка до 5000 ячеек,
    целиком или ничего: листовая статья (`PLCategoryType::LEAF_INPUT`) своей
    компании, активная пара (`FinancialResponsibilityCenterFacade::getActivePairs`),
    месяц года варианта, сумма; upsert `ON CONFLICT`, ноль без комментария
    удаляет строку, одна ячейка дважды — последняя. Не черновик —
    `BudgetVersionNotEditableException`.
- Блокировка: `BudgetVersionLock` — `pg_advisory_xact_lock('budget_version:'||id)`;
  смена статуса и сохранение ячеек одного варианта идут по очереди, статус
  перечитывается под блокировкой. Порядок: вариант → строки.
- Маршруты (`src/Budget/Controller/`, имена `budget_*`, страницы — легаси-слой в
  DS раздела ОПиУ, пункт меню в группе «Доходы и расходы»): все три HTML-страницы
  используют `budget/island.html.twig` и React-остров `budget-page` (entry `budget_page`).
  Сетка плана и план–факт — на общих с ДДС и ОПиУ `ReportTable` и `ReportToolbar`
  (`shared/report`), оболочка `report-screen`; список вариантов — обычная страница.
  Контроллеры передают `page` (versions/version/plan-fact) и данные страницы
  в `data-props`; операции сетки и переименование идут через существующий JSON API,
  создание и статусы — POST-формами с CSRF и серверным редиректом. Фильтры и вкладки
  используют действующие GET-маршруты; расчёты выполняются на сервере.

| Маршрут | Метод | Что | Доступ |
|---|---|---|---|
| `/finance/budget?year=&copy=` | GET | список вариантов года, архив отдельно; `copy` — вариант этого года: окно «Новый вариант» открыто способом «Копия» с ним (право записи) | чтение |
| `/finance/budget/versions` | POST | создать вариант: `method` = `empty` / `copy` (`copyFrom`) / `fact` (форма, CSRF `budget_version_create`, `versionId` из формы); ошибка ввода — в сессию `budget_new_form`, список открывает окно снова | запись |
| `/finance/budget/versions/{id}/status/{draft\|approved\|archived}` | POST | смена статуса (CSRF `budget_version_status{id}`) | запись; утверждение — владелец |
| `/finance/budget/versions/{id}` | GET | экран варианта React: шапка (переименование, статусы, Копировать, Выгрузить в Excel, В архив), индикатор сохранения, помощники, баннеры и сетка в одном острове; props включают `version`, `versionId`, `year`, `editable`, `canWrite`, `isOwner`, `pairs` с `projectName`/`centerName`, `gridUrl`, `cellsUrl`, `csrfToken`, `statusToken`, `renameUrl`, `plCategoriesUrl`; разрез — пилюли «Проект»/«ЦФО» в адресе `?project=&center=` (`all` — все); без параметров — все проекты и ЦФО (просмотр суммы), у компании с одной парой — она | чтение |
| `/finance/budget/versions/{id}/grid?project=&center=` | GET | JSON сетки `BudgetGridView`: пара — с комментариями и правилами; одно измерение (другое пусто или `all`) — сумма пар этого проекта / ЦФО; без обоих — сумма всех пар (`BudgetPairResolver::resolveSlice`, неизвестное значение — 422 `budget_invalid_pair`) | чтение |
| `/finance/budget/versions/{id}/name` | POST | переименовать черновик: JSON `{name}` → `{name}`, `X-CSRF-Token` (`budget_cells`) | запись |
| `/finance/budget/plan-fact?year=&version=&projects[]=&centers[]=&show=&layout=&period=` | GET | вкладка «План–факт» (React): вариант по умолчанию — утверждённый, иначе первый неархивный с подсказкой; проекты (с дочерними) и ЦФО — мультивыбор пилюлями, по умолчанию и при полном выборе — вся компания, неизвестные id отбрасываются, старый `?project=&center=` — списки из одного значения (`BudgetPlanFactFilterResolver`); `show` plan/fact/diff/percent/all («Все показатели»), `layout` columns/rows (по умолчанию: месяцы — rows, кварталы — columns), `period` month/quarter; показатель, раскладка и период помнятся в сессии (`budget_plan_fact_view`); блок «Итого» по закрытым месяцам и «План года»; факт месяца — ссылка на `finance_report_preview` с теми же фильтрами; на мобильном можно переключать итоги и подробные периоды | чтение |
| `/finance/budget/versions/{id}/plan-fact?project=&center=` | GET | JSON `BudgetPlanFactView`: план, факт, отклонение по месяцам и году; без пары — вся компания | чтение |
| `/finance/budget/versions/{id}/fill` | POST | помощник заполнения: JSON `{helper, project, center, categoryIds, months, params, apply, confirmOverwrite}` → `{cells, changed, overwrite, skipped, applied}`; без `apply` — предпросмотр; `X-CSRF-Token` (`budget_cells`) | запись |
| `/finance/budget/versions/{id}/export` | GET | xlsx варианта (`?project=&center=` — пара, без них — вся компания); лист «План» по `Infrastructure\Xlsx\BudgetPlanSheet` | чтение |
| `/finance/budget/versions/{id}/import` | POST | загрузка плана пары из xlsx: multipart `file` (≤ 2 МБ, .xlsx), `project`, `center`, `apply`, `confirmOverwrite` (`1`) → ответ `/fill` + `warnings`, `ignored`; `X-CSRF-Token` (`budget_cells`) | запись |
| `/finance/budget/versions/{id}/rules` | POST | правило статьи пары: JSON `{project, center, categoryId, baseCategoryId, percent}` → `{changed}` (пересчитанные ячейки); `X-CSRF-Token` (`budget_cells`) | запись |
| `/finance/budget/versions/{id}/rules/delete` | POST | снять правило: `{project, center, categoryId}` → `{removed}`; суммы остаются ручными | запись |
| `/finance/budget/versions/{id}/cells` | POST | JSON `{cells:[…]}` → `SaveBudgetLinesAction`, заголовок `X-CSRF-Token` (`budget_cells`) | запись |

- Строка сетки (`BudgetGridRow`): `id`, `code`, `name`, `level`, `type`, `flow`
  (`income`/`expense`/`none`), `format` (`PLValueFormat`; деньги — 2 знака,
  показатели — 4), `editable`, `values` (`Y-m` → сумма), `total`, `comments`.
- Остров (`assets/react/modules/budget/features/budget-grid/`): ввод в расходной
  статье положительным числом, хранение с минусом (решение Владельца 04.11);
  автосохранение пачкой через 1 с, правка хранит свою пару; итоги дерева —
  перечитыванием `grid` после сохранения; 409 → только чтение.
- Сетка: `BudgetGridBuilder` — 12 месяцев и колонка `total` (KPI года ≠ сумма
  месяцев) через `FinanceFacade::calculatePlTree()`; лист показывает
  сохранённую сумму, скрытые статьи пропускаются, лист без кода —
  предупреждение (в итоги отчёта не попадает). Ячейки — `BudgetCellsQuery`.
  Дерево и колонки считает `BudgetTreeCalculator` (общий для сетки и план–факт).
- План–факт: `BudgetPlanFactBuilder` — план (`BudgetCellsQuery`) и факт
  (`FinanceFacade::getPlFactAmountsByMonth`) двумя прогонками калькулятора
  (`BudgetTreeCalculator::calculateColumns`: колонка = набор месяцев, KPI
  квартала — формула от сумм квартала). Колонки (`BudgetPlanFactColumn`):
  12 месяцев, кварталы `Y-Qn`, `ytd`, `total`; месяц закрыт, если раньше
  текущего по Москве; текущий — факт без отклонения, будущий и `total` —
  только план; квартал и `ytd` сравнивают только закрытые месяцы;
  ячейка — `Domain\BudgetVariance` (`plan`, `fact`, `diff` = факт − план,
  `percent` = diff / |план|, `significant` при |%| > `THRESHOLD_PERCENT` = 10;
  план 0 при факте ≠ 0 — значимо без `%`; не-деньги — без `%` и пометки). Минус
  отклонения — хуже для прибыли и в доходах, и в расходах.
- Страница «План–факт» — срез мультивыбора (`BudgetPlanFactFilter`,
  `BudgetPlanFactBuilder::buildFiltered`): проект — с дочерними, как отчёт ОПиУ;
  план — сумма пар среза (`BudgetCellsQuery::fetchSlice`), факт —
  `FinanceFacade::getPlFactAmountsByMonthForSlice`. JSON `/versions/{id}/plan-fact`
  и помощники — точная пара (`build`, `getPlFactAmountsByMonth`).
- Системный ЦФО «Общий» (`BudgetPairResolver::isGeneralCenter`, в срезе — среди
  выбранных ЦФО) включает строки регистра без ЦФО (решение Владельца 04.11,
  вариант A) — в план–факте и в помощниках «из факта»; в фильтре подписан
  «Общий (включая «Не задано»)». Отчёт ОПиУ при фильтре по ЦФО строки без ЦФО не
  показывает, поэтому при «Общем» в фильтре ЦФО ссылок «факт → отчёт» нет;
  в остальных случаях ссылка несёт те же проекты и ЦФО, суммы совпадают.
- Помощники заполнения (`BudgetFillHelper`: `fact_month`, `last_year_fact`, `average`,
  `distribute`, `copy_right`, `percent_of`): `BudgetFillPlanner` считает
  ячейки пары черновика (только изменяемые; `sales_plan` — пропуск;
  комментарий сохраняется; арифметика — `Domain\BudgetFillMath`);
  `FillBudgetCellsAction` пересчитывает изменения под блокировкой варианта и
  пишет их через `BudgetLinesWriter` в своей транзакции. Перезапись заполненных — только с
  `confirmOverwrite`, иначе 409 `budget_fill_overwrite_unconfirmed`. В острове —
  окно «Быстрое заполнение» (`BudgetFillDialog`, чистая логика выбора и
  предпросмотра — `fill-logic.ts`): настройка → предпросмотр без `apply` →
  применение с теми же параметрами.
- `fact_month` в `/fill` — снимок факта ОПиУ текущей пары за `params.sourceMonth`
  (`YYYY-MM`, годы 2000–2100) в один месяц плана `months: [YYYY-MM]` года варианта.
  Нет ненулевого факта → пропуск (`withoutFact`). Ненулевой план сохраняется
  (`kept`), кроме явного `params.replaceExisting: true` с подтверждением замены.
  При записи клиент возвращает `previewHash` из ответа предпросмотра в теле
  запроса. Смена варианта, пары, месяца факта, записываемых ячеек или сумм → 409
  `budget_fill_preview_changed`. Если писать нечего, ответ `applied: false`.
- Excel: `BudgetPlanXlsxWriter` пишет сетку (`BudgetGridBuilder`) на лист
  «План» — шапка, служебная строка `year=…;project=…;center=…`, таблица «Код ·
  Статья · 12 месяцев · Год · ID статьи»; листья-расходы — в знаке ввода
  (положительные), итоги и показатели — как на экране. `BudgetPlanXlsxReader`
  читает тот же формат (заголовок — по колонке «ID статьи», пустое = 0, ≤ 2000
  строк). `BudgetImportPlanner` — статья по ID, без ID — по коду; только
  листья ввода; остальное по правилам помощников (`sales_plan`,
  комментарий, перезапись); итоги, неизвестные строки, другая пара или год —
  в `warnings`/`ignored`. `ImportBudgetCellsAction` — предпросмотр или запись
  под `BudgetVersionLock` тем же путём, что `FillBudgetCellsAction`.
- Правило «X % от строки»: `SetBudgetRuleAction` / `RemoveBudgetRuleAction`
  (точки входа, блокировка варианта). `BudgetRuleCalculator::recalculate()` —
  база по плану пары **без статей с правилом** (циклов и цепочек нет), X % по
  месяцам, знак по направлению статьи, источник `rule`; без своей транзакции —
  вызывают `SetBudgetRuleAction`, `SaveBudgetLinesAction`,
  `FillBudgetCellsAction`, `ImportBudgetCellsAction` в своей транзакции после
  записи (производные — в транзакции источника). Запреты: база — статья с
  правилом; цель — база другого правила. `BudgetLinesWriter::validate()`
  отклоняет ручную запись в статью с правилом; помощники и импорт её пропускают
  (`skipped`). Снятие: `rule` → `manual`. Копия варианта копирует правила.
  Сетка: у строки `rule {percent, baseCategoryId, baseName}`, `editable: false`;
  остров — метка правила и панель «Правило %» (props `rulesUrl`, `rulesDeleteUrl`).
- Пара «проект × ЦФО» из запроса — `BudgetPairResolver`; неактивная или чужая —
  `InvalidBudgetPairException` (422 `budget_invalid_pair`).
- «Итог года» в списке: `BudgetYearTotals::netProfit()` — один
  `calculatePlTree` на все варианты года (вариант = колонка), строка с кодом
  `NET_PROFIT`; нет такой строки в дереве компании — колонки нет.
- Ошибки: `BudgetExceptionListener` для `/finance/budget*` — JSON
  `{error:{code,message}}` для `/grid`, `/plan-fact`, `/cells`, `/fill`, `/export`, `/import`, `/rules` и `Accept: application/json`:
  404 `budget_version_not_found`, 422 `budget_invalid_input` /
  `budget_invalid_pair`, 409 `budget_fill_overwrite_unconfirmed` /
  `budget_version_not_editable` / `budget_year_already_approved` /
  `budget_invalid_transition`, 403 `budget_approval_forbidden`; HTML-формы
  показывают ошибку тостом.

## Модуль Cash
### Счета и кассы

GET /api/cash/accounts возвращает счета активной компании обоих статусов и остатки из дневного регистра на московскую дату. POST, PUT, close и reopen требуют FINANCE_WRITE и cash_api. SaveMoneyAccountAction сериализует назначение основного по компании. Закрытие берёт блокировку импорта, затем пересчёта и строку счёта, проверяет отсутствие bank_api_source и нулевой остаток. Новая операция и перевод проверяют активность под блокировкой пересчёта. CashTransactionFormResponse передаёт is_default.

/accounts/, /accounts/new и /accounts/{id}/edit открывают остров money-accounts. Параметры q, tab, page, limit сохраняют выборку.

`CashFacade::balanceSources(string $companyId, string $from, string $to, ?string $sourceId = null, ?int $limit = null, int $offset = 0): array` — живые операции по occurred_at включительно, со строками разбивки. Внутренний перевод даёт один источник с ID пары, повреждения возвращаются с issue.
- CashFacade::dealRefund блокирует исходящую операцию и исключает разбивку, перевод, обычную связь cash_refund и существующий документ ОПиУ. Доходная статья категории допустима для прямого возврата по сделке. Признаки создания ОПиУ из ДДС не меняются.

### Связи возвратов ДДС

В журнале GET /api/cash/transactions поле refund равно null без связи. Иначе status — refund, partial или full, decision — pending при любом нерешённом возврате, mixed при разных принятых решениях или общее reverse, keep, exclude. Фильтры списка не ограничивают состав возвратов оплаты. Просмотр и редактирование используют CashTransactionPage::refundSection.

В cash_refund возврат целиком относится к одной исходной операции, у исходной допустимы несколько возвратов. LinkCashRefundAction блокирует компанию для чтения и обе строки в порядке UUID, проверяет открытый период и актуальную сумму через CashRefundQuery. Подбор в пределах компании по контрагенту, валюте, противоположному направлению, дню и остатку. Исключены переводы и цепочки. При изменении ключевых реквизитов или удалении связь снимается триггером. Связь информационная, не меняет документы ОПиУ, разнесение и суммы ДДС.

Решение по ОПиУ хранится отдельно в cash_refund_pl. После решения нельзя снять связь, существенно изменить или удалить исходные операции и их документы до отмены решения. Обычные пути создания документа из ДДС под блокировкой исключают связанные операции и отдельное сторно по направлению статьи (PLFlow::isRefundFor). Положительная сумма документа возврата вычитается из статьи по прежним правилам.

RefundPlReview строит проверяемый снимок пары, DecideRefundPlAction повторяет расчёт под блокировкой обеих операций. exclude исключает возврат из признания, keep сохраняет или создаёт только исходный документ, reverse связывает существующие документы или создаёт недостающие. balance отдельно признаёт остаток после исключения. reset снимает решение без удаления документов. Активное сторно продолжает защищать исходный документ и связь. Смена направления операции ДДС не может создать одиночное сторно. Смена движения статьи связанного активного документа запрещена. Сторно получает статью, проект и ЦФО исходной строки. Нужен один активный документ с одной положительной строкой на каждой уже проведённой стороне.

### Cash transaction auto-rule governance

- В журнале активных правил видны автоматические правила и предложения. В окне операции выводятся отдельно предложения правила и ИИ. При отклонении или принятии обновляется список. Отчёт `/cash-transaction-auto-rules/quality` с Finance Read ведёт к операциям из покрытия, конфликтов и отсутствия совпадений. Детализация версии связывает назначения, подтверждения, ручные исправления, совпадения и случаи с неоднозначной историей.

- Режимы правила — `disabled`, `suggest`, `automatic`. Включение, смену режима и остальные правки подписывает проверка версии. Режимы запуска SAFE и замены по-прежнему относятся к автоматическому расчёту. Состояние предложения хранится отдельно от автоматической активности, поэтому прежний воркер его пропускает.
- Предложения статьи рассчитываются по текущей операции отдельно от победителей автоматического расчёта. Обновление от прежней версии приложения сохраняет режим предложения. `GET /api/cash/transactions/{id}/auto-rule` возвращает `suggestions` с версией. Подпись решения доступна Finance Write. `POST /api/cash/transactions/{id}/auto-rule/suggestions/{ruleId}` с тем же правом и CSRF перепроверяет правило и операцию. Одно решение на операцию и версию правила хранится в `cash_auto_rule_suggestion_decision`. Принятие меняет статью и разбивку с источником `manual` под блокировкой операции. Назначенная статья закрывает дальнейшие изменения из подсказок.
- Сравнение редакции показывает совпадающие определения, доказуемые противоречия и наблюдаемые пересечения с примерами и размером выборки. Альтернативный ранг сохраняет приоритет первым и сравнивает порядок точности признаков только в предпросмотре.
- `CashAutoRuleQualityQuery` относит назначения к дате аудита и версии. Подтверждённое назначение связывается с явным вердиктом до следующей смены статьи. Ошибка атрибуции из-за совпавшего времени выделяется отдельно. Проверенная точность делит подтверждения на сумму подтверждений и исправлений. В сравнении ранга совпадение с актуальным вердиктом считается на операциях со сменившимся победителем статьи.
- Покрытие использует дату платежа, актуальный источник статьи и суммы отдельно по валюте и направлению. Переводы, удалённые операции, закрытый период и многострочные разбивки исключены из состава допустимых. Рабочий расчёт пишет в `cash_auto_rule_evaluation` уникальную строку на операцию и день, сохраняет все совпавшие версии и исходы за этот день. Отчёт считает уникальные операции по каждому исходу за период. Начало сбора новых фактов определяется отдельно от исторического журнала конфликтов. Счётчики и детализация используют общий состав фактов.

- Редактор автоправил выбирает группу и версию сравнения. Новый черновик получает версию 2. Для сохранённого правила редактор использует его версию. Справочник `/cash-transaction-auto-rules/merchant-aliases` доступен с Finance Read, привязка и снятие — с Finance Write и CSRF. Их предпросмотр сравнивает текущий и предлагаемый расчёт на первых 50 совпадениях названия среди последних 2 000 операций за шесть месяцев.

- Карточные условия в версии 2 требуют явно заданного направления. Поля включают название из выписки, распознанного продавца, MCC, терминал и вид операции. У одного продавца покупка и возврат оцениваются раздельно. Явный контрагент операции имеет приоритет. При двух или более связанных активных контрагентах продавец по варианту названия не определяется. Распознавание служит входом того же расчёта автоправил. Связь сама не пишет контрагента или статью в операцию.
- Справочник вариантов названия в Cash хранится в `cash_merchant_alias`. Ключ привязки — компания, нормализованное название и контрагент. Снимок активных привязок перечитывается между запросами и сообщениями. Карточные признаки и распознанный продавец включены в подпись применения. Подтверждение редакции правила учитывает снимок действующих привязок компании. В предпросмотре есть `card_payment` при наличии признаков и состояние распознавания `explicit`, `linked`, `ambiguous` или `unresolved`.

- Условия автоправила объединены тремя группами. Все обязательные должны совпасть, среди альтернатив достаточно одной, ни одно исключение не должно совпасть. Отсутствующая группа не ограничивает совпадение. Ранг учитывает число обязательных условий, один балл за группу альтернатив, если её не гарантирует обязательное условие, и один за явно заданное направление. Группа и версия сравнения входят в подпись.
- Существующие правила сохраняют версию сравнения 1 и обязательные условия. Версия 2 применяет нормализацию Cash к назначению и названию контрагента: регистр, е/ё, Unicode-пробелы и пунктуация с сохранением разделителей в идентификаторах. Фразы вводятся по одной на строку. Поиск фраз и слов учитывает границы, отсутствие текста не удовлетворяет отрицательным операторам. ИНН сравнивается целиком. В новом снимке объяснения есть `comparison_version` и `conditions[].group`, в старых снимках эти поля могут отсутствовать.

- Назначать можно активную несистемную статью без дочерних. Для ANY действует направление статьи или ближайшего предка из `CashflowCategoryTreeBuilder::flow()`. Явный INFLOW или OUTFLOW ограничивает саму операцию и допускает обратное направление статьи для сторно. При недоступной цели пропускается только статья без подстановки следующего правила. Остальные поля планируются независимо. В подтверждение входит унаследованное направление цели. При сохранении статья повторно проверяется после блокировки и обновления дерева.
- Вердикт по текущему назначению защищает статью от `replace_auto_assigned` до отмены или следующей смены статьи, включая подтверждение решения ИИ. Источник разбивки при подтверждении не меняется. Обе связанные операции CashTransfer исключаются из диапазона и защищены при прямом вызове. Сам по себе isTransfer не означает принадлежности к агрегату.
- При изменении currency, importSource, docType и isTransfer listener также ставит проверку в очередь. Условия суммы допускают группы тысяч через пробел. Семантические дубли условий запрещены при сохранении. Для старого правила проверка моделирует удаление повторов на копии, до подтверждения действует прежняя специфичность.

- `CashTransactionAutoRule` is company-owned and has an immutable company, a Doctrine-managed optimistic-lock `revision`, lifecycle timestamps, and nullable user IDs for create/update/disable actors.
- Создание, изменение и повторное включение проходят через предпросмотр и подтверждение с правом записи финансов. Форма сравнивает действующий набор с предложенным на одних и тех же операциях. До подтверждения обработчик использует прежние правила. Подпись связывает компанию, пользователя, UUID правила, условия, назначаемые поля, приоритет и версии. При сохранении сервер сверяет снимок под блокировкой, повтор определяет по записи аудита. Отключение и удаление остаются отдельными действиями.
- Условие назначения платежа поддерживает `CONTAINS`, `NOT_CONTAINS` и `EQUAL`; регистр и е/ё нормализуются одинаково. Пустое назначение не удовлетворяет ни одному из трёх операторов.
- One matcher is shared by preview, manual apply, and the worker. It resolves category, project, ЦФО, and counterparty by the same priority, specificity (condition count plus a direction constraint), and immutable-rule-ID ordering. Project and ЦФО winners are then applied as one validated pair; category and counterparty remain independent.
- Exact conditions may additionally match a company-owned money account, currency, import-source identifier, transfer flag, and normalized document type. Money accounts use a foreign-key identity and are restricted to the rule company. Missing import lineage is represented explicitly by `__MISSING__`; it is not treated as an empty condition value. Existing source data is not normalized or backfilled by the rule module.
- Пересчёт периода сохраняет проверенный состав в `cash_auto_rule_run` и `cash_auto_rule_run_item`. Победители вычисляются по всем активным правилам. Фильтр ограничивает изменения выбранными победителями и сохраняет пару проекта и ЦФО. Предпросмотр учитывает подтверждения и ручную разбивку, разделяет замену назначений ИИ и правил. Отдельное подтверждение связывает сотрудника с сохранённым запуском.
- `EnqueueCashAutoRuleRun` отправляет только строки снимка через `ApplyCashAutoRuleRunItem` в `async_pipeline`. Воркер сравнивает отпечаток под блокировкой операции. Изменение и итог строки фиксируются одной транзакцией. Повторы применяют только ожидающие строки. Результат с исчерпанными ретраями виден в запуске. Для восстановления отправки используется повторное подтверждение того же запуска.
- The company-scoped rule editor preview always models the `safe` application plan; it does not predict `replace_auto_assigned` changes. It uses one active-pair snapshot, limits only displayed rows, and calculates full-period counts plus independent month, currency, resulting-category, resulting-project, and resulting-ЦФО breakdowns.
- Отчёт кандидатов доступен с Finance Read в активной компании. Строгий поиск за 180 дней требует пять подтверждённых операций на трёх датах с одной статьёй и предлагает одно точное условие. Общий отбор кандидатов проверяет текущее назначение по аудиту или действующему вердикту финансиста. Разбивка на несколько строк и операции из связанных переводов исключаются.
- Составные кандидаты строятся на 180 днях до отдельной проверки на следующих 30 днях. Проверка показывает долю целевой статьи и примеры иных назначений, включая подтверждённые операции со статьями, недоступными для автоправила. Месячная повторяемость служит основанием рекомендации. Для расширенного поиска выборка ограничена 5 000 подтверждёнными операциями, при превышении отчёт сообщает о лимите. Проверенный кандидат открывает отключённый черновик в версии сравнения 2.
- `cash_rule_phrase/v1` получает через ServiceGateway обезличенные назначения одного контрагента по действующим лимитам компании. Cash фиксирует окна в `cash_rule_phrase_search`, проверяет фразу локально и использует её как обязательное условие или исключение. Для исключения целевые примеры берутся из исправлений действующей редакции правила «контрагент и направление». Редактор привязывает условие к этой редакции и проверяет его вместе с остальными условиями. Новые поиски показывают отдельно позднее окно и предшествующую локальную историю, включая операции за пределами выгрузки. Старые поиски отображают проверку по общей истории. Отклонение кандидата требует Finance Write и CSRF. Определение запоминается по компании в `cash_rule_candidate_dismissal`. Лимиты выдачи применяются к оставшимся кандидатам. Создание и уточнение правил проходят штатный редактор с подтверждением редакции.
- В списке правил статистика за период сгруппирована по версиям. Источник назначений и ручных исправлений — аудит поля статьи, период определяется по моменту назначения. Для каждой компании первое фактическое применение открывает период наблюдения. Неоднозначные совпадения старых событий в пределах одной секунды не засчитываются как исправления; новые события аудита имеют микросекундную точность. Конфликт статьи записывается при реальном применении один раз на компанию, правило, версию и операцию. Для конфликта период определяется по первому наблюдению. Счётчик и список операций используют общий запрос.
- A category/counterparty conflict skips only its field. A project or ЦФО conflict blocks both paired changes. Existing custom pairs are preserved, the exact `PROJECT_GENERAL × CFO_GENERAL` pair is an eligible placeholder, incomplete/unavailable pairs fail closed, `CF_UNALLOC` remains empty for category filling, and null rule targets never clear transaction fields.
- Range processing has two explicit modes. `safe` preserves the existing fill-only behavior. `replace_auto_assigned` may additionally replace an assigned category or the complete project×ЦФО pair only when the latest same-company field audit proves that the current value was assigned by an auto rule and still equals that audit's `after` value. A later manual audit, unknown provenance, conflicting same-second audit, or a manually owned half of the pair fails closed and preserves the complete pair. Counterparties are never force-replaced, and a missing current winner never clears an old value.
- Each actual auto-rule mutation persists one `AuditLog` for the `CashTransaction` in the same flush. Its diff contains a range/transaction correlation UUID, apply mode, per-field rule ID/revision, and changed field before/after IDs; descriptions, INNs, and bank payloads are excluded. User-launched range work also propagates the initiating user ID to the audit record.
- Range messages propagate one correlation UUID to every child transaction message and safe structured log. Optional message fields plus native-serialization wakeup keep payloads queued before this contract backward-compatible.
- Рабочий расчёт одной операции загружает активные правила компании для её направления и ANY. Подготовленный текст по каждой версии сравнения переиспользуется только внутри текущего расчёта. При выполнении подтверждённого пересчёта воркер перечитывает все активные правила и сверяет отпечаток с сохранённым.
- События Doctrine передают необязательный XID записи PostgreSQL в сообщение диапазона или резервной обработки операции. XID версии строки учитывает полный откат и откат к savepoint. Пока запись не зафиксирована, сообщение откладывается на 10 секунд через стандартную отправку Messenger без расхода попытки обработки. При подтверждённом PostgreSQL откате сообщение завершается без применения. Если PostgreSQL уже удалил статус XID, обрабатывается только исходная операция. Диапазон читает UUID операций и передаёт дочерним заданиям ту же корреляцию, режим и инициатора. Одиночное задание остаётся для операций, которые фиксируются после выборки диапазона.
- `AutoRuleDispatchGuard` carries the application plan during that flush so the generic transaction audit subscriber does not duplicate the explicit provenance record.
- `app:cash-auto-rules:assign-general-cfo` is a manual transition command for Stage 7.9.2. It is read-only by default and targets only active `PROJECT_GENERAL` rules without a ЦФО. `--execute` requires an existing approving user UUID and the exact candidate count from dry-run, validates every company's active `PROJECT_GENERAL × CFO_GENERAL` pair before changing any rule, and commits all assignments atomically through Doctrine so rule revision and actor metadata are preserved. It never applies rules to transactions or processes history.

### Cash: разбивка транзакции ДДС по категориям (`cash_transaction_split`)

- `CashTransactionSplit` — строка разбивки: транзакция, `string $companyId`, категория ДДС, положительная сумма и `CashTransactionSplitSource` (`manual` / `auto` / `import`). Уникальна пара (транзакция, категория); удаление транзакции каскадно удаляет строки.
- `CashTransaction::replaceSplits()` — единственная точка проверки инвариантов набора: состав непустой, сумма строк строго равна сумме транзакции, категории не повторяются, все строки принадлежат этой транзакции. При количестве строк больше одной запрещены категории с `allowPlDocument = true` — документы ОПиУ строятся из одной категории транзакции, и мультиразбивка их семантику не поддерживает. Строки с совпадающей категорией переиспользуются, а не пересоздаются: пара DELETE+INSERT по одному ключу в одном flush падает на уникальном индексе.
- `CashTransactionSplitSynchronizer` — dual-write на переходный период: строки повторяют `cash_transaction.cashflow_category_id` один в один, включая её пустое состояние (нет категории → нет строк). Вызывается из ручного создания и редактирования (`CashTransactionService`), воркера автоправил и ручного применения правила в контроллере. Синхронизация безусловна: защита ручной категоризации от автоправил живёт на уровне колонки (режимы `SAFE` и `REPLACE_AUTO_ASSIGNED` плюс провенанс из `AuditLog`), и дублировать её на уровне строк нельзя — ранний выход оставил бы колонку и строки рассинхронизированными.
- Происхождение строк описывает колонка `source`, а не аудит: `CashTransactionAutoRuleProvenanceResolver` восстанавливает провенанс скалярного поля из истории `AuditLog` и на коллекции не работает. На поле `splits` резолвер не расширяется. `source` меняется только вместе с категорией: правка суммы его не трогает, иначе редактирование суммы человеком помечало бы авто-категорию как ручную.
- Суммы строк валидируются на точность до двух знаков: bcmath со scale 2 усекает лишнее, а `NUMERIC(18,2)` округляет, поэтому без проверки «1.999» прошло бы инвариант как «1.99» и легло бы в БД как «2.00».
- Изменение состава строк пишет один aggregate-`AuditLog` на `CashTransaction` с `diff['splits'] = [before, after]`. Не аудируется только состав новой транзакции — он покрыт её CREATE-записью; первое назначение категории существующей транзакции (например пришедшей импортом) аудируется, потому что дифф скалярной колонки не содержит `source`. Во время работы автоправил запись подавляется, потому что план правила пишет собственный аудит.
- `app:cash:backfill-transaction-splits` переносит колонку в строки: батчами, идемпотентно (берёт только транзакции без строк), `source` определяется существующим провенанс-резолвером. Без `--execute` только считает объём. `app:cash:verify-transaction-splits` сверяет построчно — состав, суммы, company/категорию, orphan-строки — и печатает своё покрытие; ненулевой exit code при любом расхождении.

- Stage 3 разбивки ДДС: все читатели категории транзакции переведены на строки `cash_transaction_split` — отчёт ДДС, ведомость, тех. сверка ops, экспорт и агрегации `CashTransactionRepository`, candidate-query автоправил, prefiller, AI-агент, `PaymentPlanMatcher`, оба пути создания документа ОПиУ и шаблоны. Колонка `cash_transaction.cashflow_category_id` остаётся только на пути записи (dual-write) до отдельной contract-задачи.
- `CashFacade::serializeTransaction()` отдаёт массив `splits` (`categoryId`, `categoryName`, `amount`). Поле `category` сохранено для обратной совместимости и заполняется, только когда строка одна; при разбивке оно `null`, потому что одна категория из нескольких была бы ложью для интеграции.
- Транзакция без категории строк не имеет, поэтому все читатели используют `LEFT JOIN` и `COALESCE(split.amount, t.amount)` там, где такие транзакции обязаны учитываться. `INNER JOIN` молча выкинул бы их из ведомости, выгрузки и дашборда.
- Потоковый экспорт (`iterateByCompanyWithFilters`) переведён с `toIterable()` на `getArrayResult()`: Doctrine запрещает итерировать запрос с join коллекции, а одна строка выгрузки на строку разбивки без такого join не получается. Потолок зафиксирован в коде.

- Stage 4 разбивки ДДС: ручная разбивка сделана отдельным действием `/finance/cash-transactions/{id}/splits` (`CashTransactionSplitsController`), а не переделкой формы транзакции — обычная операция с одной статьёй пишется прежним путём. `SaveCashTransactionSplitsAction` собирает строки с `source = manual`, отдаёт проверку инвариантов агрегату, проецирует legacy-колонку и снимает устаревший `PaymentPlanMatch`.
- `SaveCashTransactionSplitsAction` сохраняет состав, проекцию, аудит и снятие сопоставления одной транзакцией под блокировкой исходной `cash_transaction`. `UpdateCashTransactionAction` использует ту же блокировку через `CashSettlementSourceLifecycle::lockWithComposition()`, который перечитывает источник, компанию и загруженные дочерние строки. Для мультиразбивки обычная форма запрещает изменение нормализованной суммы, валюты и категории (`CashTransactionMultiSplitException`); остальные поля можно редактировать. Операция с действующими документами ОПиУ не переводится в мультиразбивку.
- При разбивке колонка `cash_transaction.cashflow_category_id` проецируется в системную «Не распределено», а не в `NULL`: суммы отчёта по колонке остаются верными, и точкой невозврата остаётся только `DROP COLUMN`.
- Автоправила не трогают вручную разбитые операции: `CashTransactionAutoRuleService::getSkipReason()` возвращает `CashTransactionAutoRuleSkipReason::MANUAL_SPLIT`. Проверка стоит там же, где «удалено» и «закрытый период», а не в синхронизаторе строк — ранний выход в синхронизаторе оставил бы колонку и строки рассинхронизированными.
- `CashflowCategoryRepository::findOneByIdAndCompanyId()` — выбор статьи из формы строго в пределах компании.

### Cash: валютный контракт счетов и обычных транзакций

- `App\Cash\Enum\FiatCurrency` — единый список поддерживаемых валют Cash:
  `RUB`, `USD`, `EUR`, `KZT`; формы, DTO и import/write-paths не должны
  дублировать этот список строковыми массивами.
- Валюта `MoneyAccount` задаётся при создании и неизменяема после первого
  сохранения. Для уже сохранённого счёта смена валюты требует отдельной
  миграционной процедуры, а не обычного редактирования. `CRYPTO_WALLET`
  остаётся вне fiat-контракта и сохраняет свои существующие коды валют.
- Валюта `CashTransaction` является производной от выбранного счёта. Ручная
  запись, `CashFacade` и импорты отклоняют неподдерживаемую валюту и mismatch
  со счётом; при допустимой смене счёта транзакция получает его валюту.
- Пользовательские ссылки транзакции (счёт, контрагент, статья, проект и ЦФО)
  разрешаются только в пределах компании транзакции; переданный UUID другой
  компании не превращается в Doctrine reference.
- Валюта PaymentPlan определяется счётом. Без счёта currency задаёт фиат, NULL означает RUB.
  Автоматический matcher сопоставляет план и факт одной валюты (см. «Cash: плановые платежи — сопоставление»). Существующие сохранённые связи
  остаются читаемыми независимо от валюты для обратной совместимости.

### Cash: курсы ЦБ РФ (`fx_rate`)

- `fx_rate (currency, rate_date, rate)` — официальный курс ЦБ РФ: рублей за единицу валюты на дату,
  на которую курс установлен; первичный ключ `(currency, rate_date)`. Справочник общий для всех
  компаний, данных компаний в нём нет. Сущности нет: запись и чтение — `Infrastructure\Query\FxRateStore`
  (DBAL), таблица описана в `CashSchemaExtension`.
- Валюты — `CbrRateClient::CODES` (`USD`, `EUR`, `KZT`). Валюта без кода ЦБ (криптокошелёк) курса не имеет.
- В таблице только дни, на которые ЦБ устанавливал курс. «Курс на дату» — последний установленный
  не позже неё (`FxRateTable::rateOn()`); раньше первого курса в таблице — `null`, у `RUB` всегда `1`.
- Загрузка — `app:cash:fx-rates:sync` → `Application\Fx\SyncFxRatesAction`: по валюте запрос
  `XML_dynamic.asp` (адрес — `CBR_RATES_URL`, умолчание в `config/services.yaml`) с последнего
  сохранённого дня по завтра (курс на завтра ЦБ устанавливает сегодня после обеда), первый раз — с `SyncFxRatesAction::HISTORY_START` (01.01.2020).
  HTTP вне транзакции; запись — один `INSERT … ON CONFLICT DO UPDATE` на валюту, поэтому повтор и
  одновременный запуск строк не плодят. Из ответа берётся `VunitRate` — курс за единицу (у тенге
  `Value` — за 100); запись другой валюты, с датой вне запрошенного диапазона, с курсом вне `numeric(18,8)` или
  два разных курса на одну дату — нарушение контракта.
- Итог запуска: ЦБ недоступен — нет ответа, не 200 или вместо XML заглушка «технические работы» —
  `warning`, exit 0 (повтор по расписанию); XML не по контракту, курсов
  валюты нет вовсе или последний старше 14 дней (новогодние каникулы — до 12 дней без курса) — один
  агрегированный `error` `FX rates sync needs attention.` и exit 1. Устаревшие курсы чинит следующая
  удачная загрузка, ответ не по контракту — правка клиента.
- Отчёт показывает курс остатка счёта с датой, которой ЦБ его установил (`FxRateTable::rateDateOn()`):
  пока загрузка стоит, отчёт считается по последнему известному курсу, и это видно на странице.

### Cash: ставка НДС операции ДДС

- `Cash\Service\Vat\VatPolicy::decideForCash(string $companyId, CashDirection,
  occurredAt)` — ставка операции ДДС, созданной или изменённой через `AddCashTransactionAction`
  (форма, `CashFacade::createTransaction()`, Telegram) и
  `UpdateCashTransactionAction` — через `CashTransactionService::applyVat()`;
  банковский и файловый импорт НДС не выделяют;
  результат пишется в `vatRatePercent`/`vatAmount`. НДС выделяется только из
  расходов; режим НДС — налоговый профиль компании на дату операции
  (`CompanyTaxProfileFacadeInterface::taxProfileOn()`): нет профиля и «без НДС» —
  без НДС, УСН 5% / 7% — фиксированная ставка, общие ставки — общая ставка на
  дату операции.
- Ставка режима — `Company\Enum\VatMode::ratePercentOn(date)` (общий источник для
  Cash и переменной `VAT_RATE` формул ОПиУ); общая ставка: 18% до 2019, 20% с 01.01.2019,
  22% с 01.01.2026; граница по календарной дате операции в её часовом поясе.
  Сохранённые операции при смене справочника не пересчитываются.

### История операций, удалённые и форма перевода

GET /api/cash/transactions/audit ограничен компанией и классом CashTransaction. Параметры from, to включают обе даты события. action, actor (UUID из истории или system), transaction и q (контрагент, назначение, точная сумма) действуют совместно. Порядок created_at и id убывающий. actors собирается в пределах компании. operation содержит дату, подпись, сумму со знаком и валюту, при физическом удалении возвращается null. Индекс idx_audit_company_class_date_id покрывает компанию, класс, дату, id и автора.

Удаление из карточки фиксирует SOFT_DELETE до flush. Списки удалённых возвращают deleted_by по последнему событию удаления или восстановления. Для переводов берётся операция списания. Когда автора нет, поле равно null.

GET /api/cash/transfers/form возвращает balance для каждого доступного счёта по AccountBalanceProvider на московскую дату default_date. Подсказка на клиенте не блокирует сохранение. В пересчёте автоправил подтверждённый запуск обновляется при pending > 0 в видимой вкладке, повторная отправка доступна при dispatch_failed.

### Cash: агрегат перевода между денежными счетами (`cash_transfer`)

- `CashTransfer` связывает ровно две уникальные `CashTransaction`: исходящую
  ногу со счёта-источника и входящую на счёт-получатель. Суммы и валюты не
  дублируются в агрегате: источником истины остаются транзакции.
- Обе ноги принадлежат одной компании, разным активным не-криптовалютным
  счетам и имеют одну дату. Они помечены `isTransfer=true` и содержат по одной
  строке разбивки: `CF_TECH_OUT` для списания и `CF_TECH_IN` для поступления.
  Это обязательные активные системные дочерние категории корня `CF_TECH`.
- Для перевода в одной валюте фактические суммы должны совпадать, FX-поля
  остаются `NULL`. Кросс-валютный v1 разрешает только `RUB↔USD` и `RUB↔EUR`;
  пользователь передаёт обе фактические суммы, а агрегат хранит производный
  effective rate «валюта назначения за единицу валюты источника» со scale 18,
  датой операции и источником `manual_effective`. Float не используется.
- `CreateCashTransferAction` выполняет агрегат, ноги, разбивки, аудит и
  пересчёт обоих счетов в одной DB-транзакции. PostgreSQL advisory lock и
  unique `(company_id, idempotency_key)` сериализуют повторную команду;
  duplicate-result не повторяет side effects. Snapshot cache инвалидируется
  один раз после commit. Ключ идентифицирует первую принятую команду, не
  является dedupe hash её полей и должен повторно отправляться только с тем же
  payload; повтор всегда возвращает исходный агрегат.
- Технические ноги обходят VAT, `PaymentPlanMatcher` и автоправила. Комиссия
  банка является отдельной обычной исходящей операцией, а не третьей ногой.
- `CashTransferLifecycleAction` удаляет или восстанавливает агрегат и обе ноги
  только вместе, под company-scoped pessimistic lock и в одной DB-транзакции.
  Операция повторно проверяет состояние пары и открытость периода, пишет аудит
  агрегата и обеих ног, пересчитывает оба счёта в стабильном UUID-порядке и
  инвалидирует snapshot cache один раз после commit.
- `UpdateCashTransferAction` (`CashFacade::updateTransfer()`, коммитит сам)
  правит перевод на месте: дату, оба счёта, обе суммы и примечание; ID агрегата
  и ног сохраняются, split-строки `CF_TECH_OUT`/`CF_TECH_IN` переиспользуются.
  Проверки счетов и периода — общий `CashTransferGuard` (как у create/lifecycle);
  закрытый период проверяется по старой и по новой дате. Курс пересчитывается из
  сумм, инварианты пары повторяет `CashTransfer::amend()`. Защита от потерянной
  правки — `CashTransfer::getVersionToken()` (sha256 редактируемого состояния,
  не `updated_at`: колонка хранит секунды); расхождение →
  `CashTransferConcurrentModificationException`; ABA (чужая правка, вернувшая
  прежнее состояние) конфликтом осознанно не считается. Повтор правки, уже
  приведшей к запрошенному состоянию, — no-op без аудита и пересчёта. Суммы
  проверяются калькулятором курса по сырому вводу, как при создании. Проверки
  идут вне транзакции по перечитанной паре (отказ не закрывает EM) и
  повторяются под блокировкой. Порядок блокировок правки: `FOR SHARE` строки
  `companies` (держит закрытие периода до commit) → `FOR UPDATE` агрегата →
  обеих ног по UUID; затем `refresh()` агрегата, ног, компании и выбранных
  счетов. «Изменений нет» решается только под блокировкой. Удаление и
  восстановление перечитывают агрегат и ноги после `FOR UPDATE`. Аудит: UPDATE агрегата (всегда) и
  ног с диффом. Пересчёт: объединение старых и новых счетов в UUID-порядке с
  min(старая, новая дата); snapshot cache — после commit.
- Обычные edit/delete/restore, ручная разбивка и bulk-delete отвергают
  транзакцию, если она является ногой `cash_transfer`. Legacy-транзакции с
  `isTransfer=true`, не связанные с агрегатом, сохраняют прежнее поведение и
  не спариваются автоматически.
- ДДС-отчёт читает технические split-строки в исходной валюте каждой ноги:
  same-currency перевод даёт нулевой net, а cross-currency перевод остаётся
  двумя независимыми движениями без пересчёта и смешанного итога. Soft-delete
  агрегата исключает из отчёта обе ноги.
- JSON API — `/api/cash/transfers` (маршруты `api_cash_transfer_*`): `GET /form`
  (активные fiat-счета и дата), `GET /deleted?page=` (по 50), `GET /{id}` (в том
  числе удалённый; `version`, `actions`, `edit_blocked_reason`), `POST` (201,
  `{id}`), `PUT /{id}`, `DELETE /{id}`, `POST /{id}/restore` (204). Чтение —
  `finance.read`, запись — `finance.write` и `X-CSRF-Token` (`cash_api`); чужой
  или отсутствующий перевод — 404 `cash_transfer_not_found`. Поля проверяет
  `CashTransferType`: 422 `validation_failed` с `fields`, доменный отказ — 422
  `domain_rule_violated`.
- Создание через API — `CreateCashTransferByKeyAction`: ключ повтора задаёт форма;
  тот же ключ с теми же данными возвращает тот же перевод, с другими данными или
  для удалённого перевода — 409 `cash_transfer_already_saved`. Правка передаёт
  `version` (`getVersionToken()`), расхождение — 409 `cash_transfer_changed`.
  Правка, удаление и восстановление делегируются в `CashFacade`.
- UI — `/finance/cash-transfers/{new,deleted,{id},{id}/edit}`: GET-оболочки
  React-острова `cash-transfer-pages` (`modules/cash/features/transfer`), HTML POST
  нет. Удалённый перевод или перевод с неактивным/крипто-счётом с `/edit`
  перенаправляется на просмотр, причину показывает карточка.
  Связанная нога ведёт на show агрегата и не предоставляет отдельные edit,
  split, delete, restore или bulk actions.
- Read-only команда `app:cash:verify-transfers` обрабатывает детальную область
  пакетами компаний и сверяет структуру пары, tenant/account/currency/direction,
  обязательные `CF_TECH_OUT`/`CF_TECH_IN` split-строки, суммы same-currency,
  effective-rate, pair deletion, idempotency и уникальное владение ногами.
  Две проверки глобальной уникальности (`company + idempotency key` и владение
  ногой между source/target ролями) выполняются отдельными aggregate scans,
  чтобы не скрыть нарушение на границе company batches.
  Вывод содержит только агрегированные счётчики; legacy `isTransfer=true` без
  агрегата — INFO, а не ошибка. Repair/execute режима у команды нет.

### Company → Cash: системные статьи ДДС и денежные счета по `CompanyCreatedEvent`

- `Cash\EventListener\EnsureCashflowSystemCategoriesOnCompanyCreated` на
  `App\Company\Event\CompanyCreatedEvent` вызывает `EnsureCashflowSystemCategoriesAction`:
  7 системных статей (`CF_OP`, `CF_FIN`, `CF_INV`, `CF_TECH`, `CF_TECH_IN`, `CF_TECH_OUT`,
  `CF_UNALLOC`), идемпотентно, с `flush`. Company больше не вызывает сервис Cash.
- `Cash\EventListener\EnsureDefaultMoneyAccountsOnCompanyCreated` вызывает
  `EnsureDefaultMoneyAccountsAction`: «Основной счет» (BANK, RUB) и касса «Основная»
  (CASH, RUB), `isDefault = false`. Оба создаются, только если у компании нет ни одного
  денежного счёта (любого типа, включая неактивные, — `MoneyAccountRepository::existsByCompanyId()`):
  у компании со своими счетами параллельный набор «по умолчанию» не появляется. Company (`CompanyOwnerMembershipCreator`) сущности Cash не создаёт; ID новых
  компании, участника и проекта — UUID v7.
- Оба пути создания компании — `CompanyController::new` и
  `Company\Application\CreateCompanyOwnerAccountAction` (регистрация и админка через
  `CompanyFacade::createOwnerAccount`) — диспатчат событие после flush внутри
  `wrapInTransaction`: сбой подписчика откатывает и компанию.
- Помощники представления Cash живут в модуле: Twig-расширения
  `Cash\Infrastructure\Twig\MaskingExtension` (`mask_account`) и `MoneyTotalsExtension`
  (`money_totals_widget`, `is_funds_feature_enabled`); аудит изменений `CashTransaction` —
  `Cash\EventListener\AuditLogListener` (пишет `Shared\Entity\AuditLog`).

### Cash: документ ОПиУ из транзакции ДДС

- `CreateDocumentFromTransactionAction` — единственный путь из списка и карточки (`POST /api/cash/transactions/{id}/create-from`). Отвергает мультиразбивку (`CashTransactionMultiSplitException`), перевод и закрытый период после блокировки источника; выполняет проверку остатка, создание документа, `flush()` и `FinanceFacade::updatePLRegisterForDocument()` одним `wrapInTransaction()`.
- Внутри: `EntityManager::clear()` и `CashTransactionRepository::findOneByIdAndCompanyIdForUpdate()` — вызывающий загрузил транзакцию (и коллекцию документов) до блокировки, поэтому она перечитывается под `FOR UPDATE`. Параллельный или повторный запрос ждёт commit первого и видит остаток 0: отказ «Транзакция уже полностью разнесена», второй документ не создаётся. Ключа повтора нет: документ создаётся на весь остаток.
- Сущность, переданная в Action, после вызова отсоединена (`clear()`): вызывающий использует только её id.

### Cash: удаление статьи ДДС

- На `cashflow_categories` ссылаются без `ON DELETE`: `cash_transaction`, `cash_transaction_split`, `payment_plan`, `cash_transaction_auto_rule`. Используемую статью удалить нельзя.
- `DeleteCashflowCategoryAction`: `assertCanDelete()` сущности (системная, есть дочерние — `\DomainException`) → `Infrastructure\Query\CashflowCategoryUsageQuery` → `CashflowCategoryInUseException` с числами (`DTO\CashflowCategoryUsage::summary()`: операции, отдельно удалённые, платежи календаря, правила). FK-отказ при `flush()` (ссылку добавили после проверки) переводится в то же исключение. Коммит — Action: `wrapInTransaction()` с блокировкой дерева.
- `CashflowCategoryUsageQuery($companyId, ?$categoryId)` — один SQL по компании: операция считается один раз, даже если статья у неё и в шапке, и в разбивке; возвращает только используемые статьи. Причина видна до удаления: в списке и в карточке — окно острова `cashflow-categories` (`blockedReason`): у используемой статьи кнопки удаления нет, есть причина и ссылка на операции.

### Cash: экран «Категории ДДС»

- `/cashflow-categories/` — React-остров `cashflow-categories` на session-API: `GET /api/cash/cashflow-categories` (`CashflowCategoryListQuery`, `FINANCE_READ`) — всё дерево активной компании в порядке обхода без постраничной разбивки, число запросов от числа статей не зависит; строка несёт направление с учётом предков, статью ОПиУ (имена — `PLCategoryFacade`), операции (удалённые — отдельно), связи (платежи календаря и правила автокатегоризации), причину запрета удаления, `canMoveUp`/`canMoveDown`, `canHaveChildren`. `POST …/{id}/move` `{direction: up|down}` и `DELETE …/{id}` (`DeleteCashflowCategoryAction`) — `FINANCE_WRITE`; CSRF и формат ошибок — общие для `/api/cash/`.
- Все страницы раздела (`/`, `/new?parent=`, `/{id}/edit`, `/import`, `/group-chart`) — тот же остров: оболочка `templates/cashflow_category/page.html.twig`, страница — `data-page`; HTML-маршруты только GET. HTML POST раздела нет.
- Форма: `GET …/form?parent=` (варианты родителя и статьи ОПиУ), `GET …/{id}` (карточка), `POST` (создание), `PUT …/{id}` — `Http\CashflowCategoryForm` поверх `CashflowCategoryType` и `SaveCashflowCategoryAction`. ID новой статьи — UUIDv7 клиента, он же ключ повтора: те же данные — тот же ответ, другие — 409 `cashflow_category_already_saved`. У системной статьи меняются описание, статус, разрешение и статья ОПиУ; у статьи с `group_code` закрыты родитель и вид деятельности. Закрытое поле передаётся `null`, значение в нём — 422. Версии у статьи нет: при параллельной правке остаётся последняя запись.
- Порядок (`MoveCashflowCategoryAction`, владеет транзакцией): блокировка дерева `lockTree()`, затем `lockTreeByCompany()`; обмен `sort` с соседом того же родителя. Системные статьи не перемещаются и свой `sort` не меняют: обычная статья ходит только между ближайшими системными, если прежние номера не дают нового порядка (повторы), статьи этого промежутка перенумеровываются в его границах; номеров не хватает — отказ, `canMoveUp`/`canMoveDown` этого случая не учитывают. Отказ — `CashflowCategoryMoveException` (422). Статью с `group_code` перемещать среди соседей можно.
- Дерево, поиск, меню и окно удаления общие с «Категориями ОПиУ»: `assets/react/shared/category-tree`, стили `assets/styles/components/category-tree.css`.

### Cash: выбор статьи ДДС в формах

- Поле статьи ДДС — `CashflowCategoryTreeType` (`ChoiceType` над статьями, которые передаёт
  вызывающий в `choices`; дерево — `CashflowCategoryTreeBuilder`). Тема
  `form/cashflow_category_tree_theme.html.twig` оборачивает `<select>` виджетом
  `partials/_dds_tree_picker.html.twig`; без JS работает `<select>`.
- `direction_field` — соседнее поле-enum (`CashDirection`, `CashTransactionAutoRuleOperationType`):
  значения `INFLOW`/`OUTFLOW` фильтруют дерево, остальные — без фильтра.
- `picker` — параметры виджета; `pick: any` — выбирается любой узел, группы в `<select>` не
  блокируются («Родитель» в `CashflowCategoryType`, кандидаты — `CashflowCategoryPage::regularParentChoices`).
- Строки разбивки операции — React (`operation/SplitsPage.tsx`), виджет — `shared/filters/PickerFields`.
- `EntityType` статей ДДС в формах запрещён гейтом `CashflowCategoryFieldGateTest`, исключений нет.
- Фильтры по статье (список автоправил, «Документы ОПиУ», «Операции ДДС») — тот же виджет в
  режиме «любой узел» с «Все статьи»; группа — `includeChildren=1`: статья и потомки
  (автоправила — `paginateByCompany()` со списком статей, документы — `DocumentListDTO::$includeChildren`
  и `PLCategoryRepository::findSubtreeIds()`, операции — `CashTransactionFilters`). Без флажка — точное
  совпадение. React — `CategoryTreePicker`, строки дерева общие (`assets/dds_tree_rows.js`).

### Cash: ИИ-подсказки статей ДДС (`cash_category_suggestion`)

Подсказки с решением человека и автоприменение по флагу компании за воротами
качества (`docs/tasks/ai/stages/stage-2.md`). Задача
ai-service `categorize_transactions`, контракт `ai-task/v1` `categorize_payload` /
`categorize_output`.

- Entity `CashCategorySuggestion`: компания, операция, `task_id`, статус
  `CashCategorySuggestionStatus` (`requested` → `suggested` / `no_answer` /
  `failed` / `stale`; `suggested` → `accepted` / `dismissed` / `auto_applied` /
  `stale`; `no_answer` и `suggested` у операции, ещё ждущей статью, → `stale` одним UPDATE
  `CashCategorySuggestionRepository::reopenAfterTreeChange()` после смены дерева статей — ответ выбран
  из старого дерева, операция снова кандидат (`suggested` у разнесённой человеком операции — решение
  правкой, история точности, не трогается): при замене
  ядром `ReplaceUnusedCashflowTreeWithCoreAction` (`category_tree_replaced`), при загрузке из JSON
  `ImportCashflowCategoryTreeAction` (`category_tree_imported`, в транзакции загрузки) и командой
  `app:cash:ai-suggestions:reopen-no-answer <companyId> [--execute]` (`reopened`; имя прежнее ради
  wrapper codex-console); принятие и автоприменение (`CashCategorySuggestionApplier`) сначала берут
  блокировку дерева компании, потом подсказку), статья,
  уверенность `decimal(5,4)`, вердикт, модель, версия промпта, кто и когда решил.
  Unique (`task_id`, `transaction_id`); частичный unique
  `uniq_cash_category_suggestion_open` — не больше одной открытой
  (`requested`/`suggested`) подсказки на операцию (только в миграции). FK на
  компанию и операцию `ON DELETE CASCADE`, на статью FK нет.
- «Без статьи» — один SQL-фрагмент `CashCategorizationQuery`: статьи нет или
  она `CF_UNALLOC`/`UNALLOCATED`, нет разбивки, не перевод, не удалена, не в
  закрытом периоде (`finance_lock_before`).
- `RequestCashAiCategorizationAction(companyId, limit)` — точка входа команды
  `app:cash:ai-categorize --company-id= [--limit=200]` (lock по компании) и
  cron `app:cash:ai-categorize --all-enabled` (все подключённые к ИИ компании —
  `AiTaskFacadeInterface::connectedCompanyIds()`, в том числе без новых операций;
  сбой компании не останавливает остальные). Сервис выключен для компании → ничего. Пачка до 50 операций:
  `CashCategorizationTask` (`cash_categorization_task`: `id` = `task_id =
  taskIdFor(...)`, ключ повтора, исходный payload, `dispatched_at`) и строки
  `requested` — одной `wrapInTransaction`, после commit `requestTask`. Задача с
  `requested` и последней отправкой старше 1 ч переотправляется с тем же ключом
  и payload (отметка коммитится до отправки; сервис на тот же ключ с другим
  payload ответил бы 409); строки без ответа старше 7 дней → `failed`
  (`expired`); запись задачи без `requested` удаляется. Кандидаты — без статьи,
  за 90 дней, созданы раньше чем 10 мин назад (автоправила отработали), без
  открытой подсказки и меньше 3 сбоев ответа (`expired` не считается); `no_answer` на прошлой
  версии промпта не блокирует — операция переспрашивается один раз на текущей
  (`RequestCashAiCategorizationAction::PROMPT_VERSION`, сверка с сервисом —
  `test_symfony_prompt_version.py`); не перевод
  собственных средств: фраза «перевод/перемещение собственных средств», «внутреннее
  перемещение» без слов «депозит/кредит/займ/процент» исключает операцию, пока у
  компании меньше 3 таких операций в несистемной статье (`TRANSFER_LIKE`; число
  исключённых — `CashCategorizationStats::$transferLikeSkipped` на странице «ИИ» кабинета).
  История контрагента (`operations[].history`, контракт `ai-task` v1.5.0, промпт
  `categorize_transactions/v5`): `CashCategorizationQuery::findCounterpartyHistoryFor`
  (`CashCategorizationHistoryItem`) одним запросом на пачку, один раз на пару «контрагент, направление»
  — до 3 статей, в которые люди компании относили того же контрагента в том же направлении за
  365 дней (`category_id`, `count`, `last_date`), по убыванию числа, при равенстве свежее раньше.
  Считаются только решения человека (`HUMAN_DECISION`): операции, разнесённые автоправилом, не входят.
  Места делят только статьи справочника пачки (`$categoryIds`): частая, но архивная или ставшая группой
  статья не вытесняет остальные. Без контрагента или без истории ключа нет.
  Примеры (`examples` в `categorize_payload`): к пачке —
  `CashCategorizationQuery::findExamplesFor` одним запросом, до 3 на операцию и 30 на пачку,
  решения компании за 365 дней: операции в несистемной статье с одной разбивкой, кроме статьи от
  автоприменения ИИ (`auto_applied` с той же статьёй), которую человек не подтвердил. Решение человека
  (`HUMAN_DECISION`) — ручная разбивка (правка, принятая подсказка, исправление после ИИ или
  автоправила) либо вердикт проверки статей (`cash_category_review_item.category_after_id` = статья
  операции). Того же направления; сначала тот же контрагент, у него решения человека раньше
  разнесённых автоправилом, затем общие слова назначения (`to_tsvector('russian')`). Пример со статьёй
  вне справочника пачки mapper отбрасывает; пустой список не передаётся. Эталонный набор
  (`findManuallyCategorized`) принятые подсказки по-прежнему не берёт.
  Справочник — активные несистемные конечные статьи с путём (0 или больше 1000
  → пропуск компании). ИНН и счета не передаются.
- `CashCategorizationResultConsumer`: строки `requested` по `task_id` (повтор
  результата — no-op); `rejected`/`failed` или нарушение контракта → `failed`;
  нет ответа по операции → `failed` (`missing_item`); операция уже со статьёй →
  `stale`; статья не активная конечная статья компании → `stale`; иначе
  `suggested`/`no_answer`. Только `persist()`, коммитит импорт.
- Список операций (остров «Операции ДДС»): у операции без статьи
  со статусом `suggested` — «ИИ: статья · %» и «Принять» / «Отклонить»
  (`POST /api/cash/ai-suggestions/{id}/accept|dismiss`, `FINANCE_WRITE`,
  заголовок `X-CSRF-Token` `cash_api`).
- `AcceptCashCategorySuggestionAction` — в `wrapInTransaction`: подсказка
  `FOR UPDATE` (`refresh` с блокировкой, статус проверяется после захвата), затем
  операция `FOR UPDATE` — порядок «подсказка → операция»; уже со статьёй (в т. ч. закрытый период) или статья недоступна →
  `stale`, статья человека не перезаписывается; иначе как ручная правка —
  `setCashflowCategory`, разбивка `MANUAL`, после commit
  `CashTransactionsChanged`. `DismissCashCategorySuggestionAction` — только
  статус, под той же блокировкой подсказки. Решение человека окончательно:
  параллельный запрос получает `CashCategorySuggestionStateException`.
  Логика применения — `Application\Service\CashCategorySuggestionApplier::apply()`
  (только `persist()`, транзакцией владеет вызывающий Action): с автором —
  разбивка `MANUAL`, статус `accepted`, недопустимое состояние — исключение;
  без автора (автоприменение) — разбивка `AUTO`, статус `auto_applied`, вместо
  исключения `stale` (`not_applicable`) или `null`, чтобы EntityManager не
  закрывался в цикле.
- Автоприменение: флаг `cash_ai_categorization_setting` (PK `company_id`,
  `auto_apply`, `updated_at`; нет строки = выключено), команда
  `app:cash:ai-auto-apply --company-id= [--enable|--disable]` — флаг и
  состояние ворот. Ворота — `Domain\Policy\CashAiAutoApplyPolicy`: флаг включён,
  решений по уверенным (`confidence ≥ 0.90`) подсказкам не меньше 100 и
  точность на них не ниже 0.95; решения — `accepted`, `dismissed`, «исправлено»
  и автоприменения, после которых человек сменил статью (ошибка). Правка
  операции считается решением человека только при ручной разбивке (`manual`):
  статья от автоправила или импорта ворота не двигает.
  Статистика — `CashCategorizationQuery::autoApplyGateStats()`. Подсказка
  применяется при `confidence ≥ 0.90` и вердикте сервиса `accepted`.
  `AutoApplyCashCategorySuggestionsAction` запускается первым шагом
  `app:cash:ai-categorize`: ворота закрыты → ничего; иначе до 200 подсказок
  (`findAutoApplicable`, операция «без статьи»), по каждой своя
  `wrapInTransaction` с `apply(..., null)` под `AutoRuleDispatchGuard::suppress`
  (общая запись `AuditLogListener` и постановка автоправил подавлены); applier
  пишет свою запись `audit_log` с `aiSuggestion` и `changes.cashflowCategory` —
  по ней `CashTransactionAutoRuleProvenanceResolver` считает статью
  авто-назначенной, и автоправила в режиме `replace_auto_assigned` её
  перезаписывают, пока её не сменил человек. Один `CashTransactionsChanged` после
  всех commit. В списке операций у автоприменённой статьи значок «ИИ» с
  уверенностью (`autoAppliedConfidence`), пока статья операции та же.
- Payload задачи строит `Application\Service\CashCategorizationPayloadMapper` —
  один код для постановки и выгрузки золотого набора. Статья справочника — `id`, путь,
  направление и непустое описание «что входит и почему» (`description`, до 500 символов,
  ai-task v1.2.0); промпт v4 велит сверяться с ним.
- `app:cash:ai-eval-export --company-id= [--per-category=20] [--limit=400]` —
  read-only, JSON `cash-categorize-history/v1` в stdout: справочник и кейсы
  «операция → статья» из `CashCategorizationQuery::findManuallyCategorized`
  (одна разбивка `manual`, несистемная статья, не перевод, не удалена, без
  принятой ИИ-подсказки; не больше N последних на статью); статья не из
  текущего справочника конечных — кейс пропускается. Содержит ПДн в открытом
  виде: в репозиторий — только через `python -m ai_service evals-import` с `--redact`
  (название и бренды компании → `[COMPANY]`; UUID в назначениях → `[ID]`).
- Метки точности: `accepted`, `dismissed`; «исправлено» — операция получила
  другую статью при открытой подсказке (считается запросом). `app:cash:ai-categorize-stats
  --company-id=` — доли статусов и точность `accepted / (accepted + dismissed + исправлено)`;
  состояние ворот автоприменения — `app:cash:ai-auto-apply --company-id=`.
- Предложения автоправил — `CashCategorizationQuery::findRuleProposals()`
  (детерминированно, без LLM): группа «контрагент + направление» по операциям с
  ИИ-подсказкой. Текущую статью отдельной операции подтверждает аудит ручного
  решения или действующий вердикт. Связанные переводы и недопустимые статьи
  исключаются. Подтверждение — совпадение с подсказкой, решение против — отказ
  или другая статья. Не меньше
  `RULE_PROPOSAL_MIN_CONFIRMED` (3) подтверждений одной статьи, ни одного решения
  против в группе, контрагент не в архиве, нет активного правила
  с условием `COUNTERPARTY` на него. Раздел «Предложения ИИ» на странице
  «Кандидаты правил» (`CashTransactionAutoRuleCandidateController`, данные — `GET /api/cash/auto-rules/candidates`), кнопка
  «Создать правило» — форма нового правила с `?fromTransaction=` последней
  подтверждённой операции (`CashTransactionAutoRulePrefiller`); правило сохраняет
  человек.

### Cash: проверка статей ДДС (`cash_category_review`)

Контроль статей за месяц по исключениям (делает финансовый менеджер), экран «Операции ДДС» → «Проверка»
(`/finance/cash-transactions/review`, просмотр `FINANCE_READ`, запись `FINANCE_WRITE` + CSRF
`cash_api`): страница `review` острова `cash-operations-pages`, данные — `/api/cash/category-review`. План и решения — `docs/tasks/cash-category-review/plan.md`,
`docs/tasks/cash-category-monthly-review/plan.md`.

- **Месяц** — `CashCategoryReviewMonth`: завершённый календарный, не старше года (`choices()`,
  `fromKey('Y-m')`); экран по умолчанию — прошлый. В проверку входят операции с датой в месяце и
  опоздавшие: операции других, уже закрытых месяцев, созданные, восстановленные, перенесённые датой или
  со сменой статьи (`audit_log`: `CREATE`, `RESTORE`, `occurredAt`, `cashflowCategory`, `splits`, `changes.cashflowCategory`) после последнего закрытия минус
  час (даты операций и истории назначаются до commit). Не входят удалённые, переводы, закрытый период
  (`finance_lock_before`) и уже проверенные без смены статьи после вердикта. Закрытый месяц
  (`isClosed()`) — проверка с `period_from`/`period_to` ровно по границам месяца; недельные проверки до
  12.2026 месяц не закрывают. Вердикт действует, пока статья та же и после решения (`decided_at` с
  микросекундами) нет записи истории статьи/разбивки. Уже проверенные без смены статьи отсекаются до
  топ-10 и выборки. «Принято ИИ» — пока после принятия статью не назначали заново.
- **Источник статьи** (`CashCategorySource`) выводится, а не хранится: нет статьи / «Не
  распределено» без мультиразбивки → `none`; разбивка `auto` → `ai_auto`, если последняя
  автоматическая запись истории с `aiSuggestion`, иначе `rule`; разбивка `import` → `import`;
  подсказка ИИ `accepted` с той же статьёй → `ai_accepted`; иначе `manual`. Автор статьи
  (пометка «ставили вы» и `self_check`) — автор последней записи истории статьи или принявший
  подсказку.
- **Очередь** (`CashCategoryReviewReason`): без статьи, «Прочие…», тип статьи INFLOW/OUTFLOW ≠
  направлению, нетипично для контрагента (операции с датой за 90 дней до начала месяца: ≥ 3 и
  ≥ 80% в одной другой статье), новый контрагент (нет его операций с более ранней датой, переводы не
  считаются), существенная сумма (RUB ≥ порога; без порога — 10 крупнейших RUB за месяц),
  последняя подсказка ИИ (`suggested`/`accepted`/`auto_applied`, не отклонённая) со статьёй ≠ текущей,
  статья менялась после вердикта в закрытой проверке. **Выборка** — остальные операции, по 5 на
  источник в порядке `md5(id || месяц)`; решённые строки держат места в корзине
  источника первого решения, хеш добирает только свободные.
- **Порог существенности** — `materiality()`: ручной `cash_category_review_setting.materiality_threshold`,
  иначе 1% среднего месячного оборота RUB (поступления + списания, без переводов и удалённых)
  за 3 полных месяца с округлением до 2 значащих цифр, иначе (первая операция позже начала
  этих месяцев) — топ-10.
- Entity `CashCategoryReviewItem` (`cash_category_review_item`) — снимок первого решения (вид
  `queue`/`sample`, причины, источник, статья «было») и последнее решение (статья «стало», кто и
  когда, `self_check`); вердикт `corrected`, если «стало» ≠ «было», иначе `confirmed`.
  Открытый (`review_id IS NULL`) у операции один — частичный unique
  `uniq_cash_category_review_item_open`; действует, пока статья операции равна `category_after_id`.
  FK на компанию, операцию (индекс `transaction_id`) и проверку `ON DELETE CASCADE`.
- Entity `CashCategoryReview` (`cash_category_review`) — закрытая проверка: период, кто и когда,
  порог и его источник (`CashCategoryMaterialitySource`), проверено / исправлено / сами себя.
  Unique (`company_id`, `period_from`). Entity `CashCategoryReviewSetting` — ручной порог компании.
- `RecordCashCategoryReviewVerdictAction(companyId, array<id, seenVersion>, userId, ?categoryId, month)` —
  вердикт по одной операции или группе (до `CashCategoryReviewGroup::MAX_OPERATIONS` = 50), всё или
  ничего. Блокировки: проверка компании (advisory) → операции по возрастанию ID `FOR UPDATE` до чтения
  строк → остатки по возрастанию ID счёта; версия статьи (`CashCategoryReviewRow::categoryVersion()`: статья, время последней записи
  истории, контрагент, направление, сумма) ≠ виденной на экране — отказ; закрытый месяц — отказ; НДС операции при исправлении не
  пересчитывается; «Верно» или «Исправить»; «Верно» без статьи и исправление на группу, архивную или
  системную статью — отказ; своя операция вне проверки — отказ, чужая — 404. Исправление через вложенный
  `UpdateCashTransactionAction` (закрытый период, перевод, мультиразбивка — его ошибки), статьи и
  вердикты коммитятся одной транзакцией. Группа (`CashCategoryReviewGroup::fromRows`) — нерешённые
  строки одного контрагента, статьи, направления и валюты.
  `UndoCashCategoryReviewVerdictAction(companyId, transactionId, seenVersion, month)` — отмена решения незакрытого
  месяца: «исправлено» возвращает статью «было» (запись решения остаётся недействующей и хранит снимок первого
  решения, источник на экране — из него), «верно» удаляет запись; сверка версии решения (`decisionVersion()`),
  блокировки те же, коммитит сам. Статью после решения сменили вне проверки — следующее решение берёт снимок «было» заново.
  JSON API: GET `/api/cash/category-review` (`month`, `page`, `show=all` — и решённые, `operation=ID` — одна операция),
  POST `/verdicts`, `/undo` — ответ той же схемы `CashCategoryReviewResponse`, но только с затронутыми строками,
  POST `/close`, PUT `/materiality`, POST `/ai-check`. Чужая операция — 404 `cash_category_review_operation_not_found`,
  отказ правил — 422. Экран (`modules/cash/features/category-review`) отправляет решения по одному и меняет строки на месте.
  Подсказки в один клик — `CashCategoryReviewRow::suggestions()` (ИИ и обычная статья контрагента).
  `CloseCashCategoryReviewAction(companyId, reviewId, month, userId)` — ключ повтора `reviewId` из формы
  (повтор возвращает закрытую); без вердикта у строки очереди или выборки →
  `CashCategoryReviewStateException`; к проверке привязываются вердикты её строк, остальные открытые
  вердикты остаются.
  `SaveCashCategoryReviewMaterialityAction` — ручной порог или null. Блокировки: advisory
  (`cash_category_review`, компания) первой, затем строки операции.
- Точность по источникам — `accuracy()`: строки выборки проверок, закрытых за 100 дней. Итоги —
  `monthTotals()`: 10 статей с наибольшим отклонением месяца от среднего за три предыдущих (RUB);
  `correctedAmounts()` — сумма исправленных операций по закрытым проверкам.
  Баннер «Проверьте статьи ДДС за …» на списке операций — `overdueMonth()`: с 6-го числа, если прошлый
  месяц не закрыт и в нём есть операции.
- **ИИ-перепроверка** (функция тарифа `cash_category_ai_check`): POST `/api/cash/category-review/ai-check` (`FINANCE_WRITE` +
  CSRF) → `RequestCashCategoryAiCheckMessage` (`async_pipeline`) → `RequestCashCategoryAiCheckHandler`.
  `CashCategoryAiCheckGate::refusal()` — функция тарифа (`BillingFacadeInterface::hasFeature`), подключение
  ИИ, лимит расхода, нет запроса без ответа моложе суток; проверяется на экране, в контроллере и в
  обработчике. До 1000 операций месяца с несистемной статьёй и одной разбивкой, не подтверждённых человеком
  и не перепроверенных с текущей статьёй, уходят в `categorize_transactions` без статьи: она исключена и из
  примеров, и из истории контрагента (`$excludeIds`). Entity `CashCategoryAiCheck`
  (`cash_category_ai_check`, ключ — операция) пишется под блокировкой проверки до постановки задач. Ответ —
  `CashCategoryAiCheckResultConsumer` (второй потребитель того же task_type, чужие задачи игнорирует):
  статью не меняет; пока статья прежняя, ответ вытесняет подсказку в причине «ИИ не согласен». Сбой задачи
  удаляет строку — операцию можно спросить снова. Пока ответа ждут, месяц не закрыть. Вход задачи собирает общий с подсказками
  `CashCategorizationBatchPayload`.

### Cash: идемпотентность файлового импорта и ручной транзакции

- Состояния `cash_file_import` и `bank1c_import` несут `company_id` и `account_id`. `CashImportSession::read()` проверяет активную компанию и scoped счёт до storage/preview/перехода к committed job, возвращает `CashImportSessionState` (payload + проверенный account), без повторного scoped запроса; состояние без компании или с недоступным счётом удаляется, требуется повторная загрузка.
- Экраны импорта — React-остров `cash-import-pages` (`modules/cash/features/import`, Vite entry `cash_import_pages`), страница — `data-page`; прежние адреса — GET-оболочки `cash/import/page.html.twig`. Данные и изменения — `/api/cash/import/*` (`Controller/Api/Import`, CSRF `cash_api`, чтение `FINANCE_READ`, изменение `FINANCE_WRITE`): `bank1c`, `bank1c/preview`, `bank1c/commit`, `file`, `file/mapping`, `file/preview`, `file/preview/selection`, `file/commit`, `file/jobs/{id}`, `profiles`, `logs`. Шаги живут в сессии, браузер возвращает ключ увиденного (`import_key`, `plan_id`, `preview_id`). Отказы шага — 409: `cash_import_lost` (файла нет), `cash_import_mapping_required`, `cash_import_started`, `cash_import_changed` (файл или план сменился); файл не подошёл — 422 `cash_import_file_invalid`, колонки — 422 `cash_import_mapping_invalid`, хранилище — 503 `cash_import_storage_failed`, чужой или отсутствующий профиль/задание — 404 `cash_import_not_found`. `file/commit` возвращает `delivered: false`, если задание сохранено, а очередь недоступна. `file/jobs/{id}` отдаёт `plan` только у завершённого задания: пока оно идёт, экран опрашивает состояние.
- `CashFileMappingValidator::validate()` используется профилями (создание/правка), сохранением mapping и подготовкой/подтверждением плана. Допустимы только `date`, `amount`, `inflow`, `outflow`, `counterparty`, `description`, `currency`, `doc_number` со строкой/null. Неполный черновик допустим; `validateForImport()` перед подготовкой/подтверждением требует дату и хотя бы один источник суммы (amount/inflow/outflow). Односторонние приходные/расходные профили поддерживаются как прежде. Пригодность отдельных строк и финансовые правила определяет прежний normalizer. При выборе любой колонки приход/расход сохраняется приоритет нормализатора перед amount, включая сохранение колонок и профиля. Неполная направленная пара не отбрасывается в пользу amount.
- `UploadCashFileImportAction` проверяет успешную загрузку, доступность/размер (непустой, ≤32 MiB), расширение CSV/XLS/XLSX и читаемый заголовок до записи storage. Формат/конвертация дают ошибку ввода; технический сбой storage остаётся отдельной ошибкой. Существующие пределы LegacyXlsConverter (включая 20 MiB исходника) сохранены. `TemporaryFileFactory::withExtensionPath()` обеспечивает временный файл с расширением и cleanup. Канонический storage key задаёт `CashFileStorage::storageKey()`, включая legacy чтение без расширения.
- `PrepareCashFileImportAction` создаёт либо загружает immutable план по прежнему context hash; `ConfirmCashFileImportAction` проверяет company/account/file/mapping/actor, применяет явный выбор и вызывает существующий Start Action. `CashFileDescriptionPlan::selectDescriptions()` валидирует выбранные строки, поддерживает all/none/видимую страницу и возвращает только разрешённые update_description IDs. HTTP-сессия и CSRF остаются в одноэкшеновых контроллерах; строка вне плана — 403, другой план — 409.
- `CashFileImportPage` ведёт шаги файла поверх сессии (`state`, `mapping`, `saveMapping`, `plan`), `Bank1CImportPage` — шаги выписки (`parse`, `state`, `previewId`); Session получена из Request. Прежняя нормализация кодировки 1С вынесена в `ClientBank1CImportService`, правила финансового импорта не меняются.
- Фильтры журнала `date_from/date_to` принимают только существующие даты `Y-m-d` и прямой диапазон; неверный фильтр — 422 `validation_failed` без DB date cast. Время журнала хранится в UTC; API отдаёт его и отбирает дни в поясе приложения.
- `CashFileDescriptionPlan` анализирует первый лист целиком через общую `CashFileNormalizedRows::iterate()`/`CashFileImportService::planInput()`. `CashFileDescriptionMatcher` распределяет точные совпадения прежде предложений, учитывает количественность, документ/контрагента и конфликтующие требования. Пустой текст не очищает описание; технические различия краёв/переносов игнорируются, внутреннее форматирование сохраняется. Неоднозначность не превращается в create.
- План хранится immutable JSON в `cash-file-plans/<companyId>/<sha256>.json`; reference/context связан с компанией, счётом, оригинальными bytes, mapping, инициатором и версией. В `CashFileImportJob::options` — ссылка `description_plan`, явные `selected_descriptions` и прогресс; суммы и target ID из браузера не принимаются. `StartCashFileImportJobAction` канонизирует выбор и под advisory transaction lock возвращает один job на confirmation ID.
- `ApplyCashFileDescriptionsAction` под существующим account lock обрабатывает выбранные обновления пачками100. `CashTransactionRepository::findImportCandidates` возвращает scoped scalar snapshot; `findForDescriptionUpdate` требует активную транзакцию, блокирует отсортированные company/account ID и затем читает только реально заблокированные строки с контрагентами. Проверка snapshot, описание, audit и `description_finished` атомарны. Новый managed-граф освобождается после пачки; старые managed-объекты вызывающего кода сохраняются.
- После повторного сопоставления create допускается только для исходно одобренных новых строк. Перед фактическим созданием `planInput()` должен строго совпасть с approved InputRow, включая дату/сумму; изменение parser/clock context даёт конфликт. Legacy-квота второй раз не вычитается. Старые jobs без плана сохраняют прежний путь; новые требуют обновлённого handler.
- Предпросмотр показывает весь план страницами по 50, реальный snapshot кандидата, old/new и причины. Выбор изначально пуст, хранится на сервере; сохранение колонок сбрасывает согласие. Запуск требует `FINANCE_WRITE`/CSRF, результат — `FINANCE_READ` и scoped job; повтор confirmation не отправляет сообщение повторно.
- `CashTransaction::overrideImportedDescription(string)` меняет описание и персистит `imported_description_overridden=true`; пустой текст и превышение1024 символов запрещены. Флаг по умолчанию `false`, внешняя идентичность и rawData не меняются. Повтор 1С с overwrite сохраняет защищённое описание и его dedupe hash; банковский дневной импорт пропускает существующие external ID.
- Обновление описания пишет явный `AuditLog` (old/new и инициатор плана) в транзакции применения; существующий `AutoRuleDispatchGuard::suppress()` подавляет автоправила и дублирующий subscriber-аудит, как при ручном применении правил.

- `CashFileImportService` считает дубль по количеству: каждая транзакция, бывшая в БД до импорта, закрывает не больше одной строки файла. Импорт — два прохода по файлу: первый считает строки по ключу (`dedupe_hash` — дата, сумма, назначение — и номер документа) и для каждого хеша распределяет совпадения с `CashTransactionRepository::countActiveByCompanyDedupeGroupedByDocNumber()`: строки с номером — сначала тот же номер, оставшиеся — транзакции без номера; строки без номера — всё, что осталось (максимум совпадений, пустой номер совпадает с любым); второй проход пишет строки сверх квоты. Результат не зависит от порядка строк, нарезки на пачки (200 строк) и закоммиченных пачек самого импорта: повтор файла не создаёт ничего, прерванный импорт дописывает недостающее.
- `CashFileImportHandler` — фазы захват (queued → processing, свой commit) → импорт пачками → финализация под `Infrastructure\Lock\CashImportAccountLock` — сессионным `pg_try_advisory_lock(hashtext('cash_import_account'), hashtext(company:account))`, снимается в `finally`. Занято — задание не трогается, `RecoverableMessageHandlingException` с `retryDelay` 60 с (Messenger повторяет recoverable без лимита `max_retries`). Задание в `processing` при свободной блокировке — воркер умер (сессионная блокировка снялась с его соединением): импорт продолжается, затем `recalculateCommittedRows()` пересчитывает остатки по всем строкам задания с первого старта, `warning`. `done`/`failed` — пропуск без блокировки.
- Форма создания операции ДДС (`cash_transaction_new`, React) выдаёт `idempotency_key` (UUIDv7) один на открытую форму; кабинет партнёра — `CashTransactionDTO::$idempotencyKey` (опция формы `idempotency_key`); `AddCashTransactionAction` использует его как ID: транзакция компании с этим ID уже есть — возвращается она (событие `CashTransactionsChanged` повторяется). Транзакция, совпадение с плановым платежом и пересчёт остатков — один `wrapInTransaction()`, событие — после commit. Гонку одновременных отправок останавливает PK: проигравший ловит `UniqueConstraintViolationException`, проверяет DBAL-запросом, что ключ принадлежит той же компании, и возвращает транзакцию через свежий EntityManager; ключ чужой компании — исключение.
- Коммитами импортов владеет точка входа: `ClientBank1CImportService::import()` и `CashFileImportService::import()` получают замыкание коммита (строка 1С, пачка файла) и сами `flush()` не вызывают; `ImportLogger::finish()` только помечает журнал. Коммитят `ImportBank1CStatementAction` (журнал 1С сохраняется и при отказе, если EM открыт), `CashFileImportHandler`; банковскую выписку — `BankSync\MessageHandler\SyncBankConnectionHandler` (раздел «BankSync → Cash: загрузка выписки»).
- Блокировка счёта `CashImportAccountLock` общая для всех импортов выписок: файловый (выше), `ClientBank1CImportService` (синхронный импорт 1С; занято — `CashImportAccountBusyException`, контроллер — flash и возврат к предпросмотру, предпросмотр блокировку не берёт) и загрузка выписки банка по API (`CashFacade::tryLockAccountForStatementImport()`; занятый счёт пропускается с `warning` и догружается следующим прогоном с курсора).
- Импорт 1С дедуплицирует по `external_id` с номером вхождения в файле (вне правила «по количеству»): одинаковые платёжные ордера одного файла — разные строки (ФНС взыскивает одним решением несколькими ордерами).
- Оплата картой в импорте 1С и файловом: когда назначение — покупка по карте или её возврат, а противоположная сторона в выписке — банк (получатель при оплате, плательщик при возврате; `Domain\Policy\CardPurchasePayeePolicy::isBankStandIn()`: форматы назначения Альфы, ТБанка, Сбера, Точки и слово «банк» в названии стороны), контрагент операции не заполняется и контрагент-банк не создаётся; его ставят автоправила (заполняют только пустое поле) или человек. Повтор 1С с overwrite контрагента такой операции не меняет; план повторной загрузки файла (`CashFileDescriptionPlan`) банк из колонки с контрагентом операции не сравнивает — назначенный продавец конфликтом не считается. Комиссии, проценты и прочие операции банка остаются на банке; продавец в колонке контрагента файла сохраняется. Предпросмотр 1С — статус `CARD_PAYMENT`. Загрузка выписки банка по API контрагента не ставит.
- Импорт 1С пишет в `raw_data.statementParty` противоположную сторону операции, как она названа в выписке: `name`, `inn`, `accountClass` (первые 5 цифр счёта; номер счёта не хранится). Для перевода между своими счетами ключа нет. Поле справочное: на контрагента операции не влияет.
- Файл, 1С и API Альфы сохраняют подтверждённые признаки покупки или возврата в nullable JSONB `cash_transaction.card_payment`. Источник — назначение из импорта. Импорт 1С с overwrite обновляет признаки из входной строки, при этом прежняя защита явно назначенного контрагента сохраняется. Повтор файла и дня API остаётся идемпотентным. Из произвольного текста и операций до миграции признаки не извлекаются. [Поддержанные форматы](docs/tasks/cash-auto-rule-groups-payees/card-sources.md).
- Оплаты картой, загруженные до этого правила: `app:cash:card-purchases:clear-bank-counterparty <companyId>…` снимает с них банк-контрагента тем же признаком `CardPurchasePayeePolicy`; безопасное применение автоправил к каждой изменённой операции ставит в очередь штатный `CashTransactionAutoRulesListener`, как при правке в интерфейсе. Без `--execute` только считает по банкам. Коммитит команда порциями по 100 операций, каждое снятие — запись `audit_log` (`UPDATE`, `changes.counterparty`); повторный запуск берёт остаток. Операция в закрытом периоде отклоняет компанию целиком; операция, учтённая во взаиморасчётах, останавливает команду. Удалённые операции и чужие компании не затрагиваются.
- Ремонт: `app:cash:close-lost-import-jobs --company=… [--older-than-hours=24]` закрывает в `failed` задания `queued` старше порога, чьего ID нет ни в `messenger_messages` (failed-транспорт), ни в Redis-очереди `async_sync` (stream и отложенные повторы, `Infrastructure\Messenger\RedisImportQueueProbe`: `__queue` раньше stream, два прохода, `dbindex`/stream как у Symfony; Redis недоступен — отказ). Закрытие обратимо: `CashFileImportJob::failAsLost()` ставит маркер, и доставленное позже сообщение (воркер держал его между `ZPOPMIN` и `XADD`) запускает задание — `CashFileImportHandler` принимает `isClosedAsLost()` как `queued`); `app:cash:recalculate-allocated-amounts --company=…` пересчитывает `allocated_amount`, разошедшийся с суммой операций живых документов, под `FOR UPDATE` строки транзакции. Обе по умолчанию dry-run; `--execute` требует `--expected-count` из dry-run, транзакция — в команде.
- `app:cash:close-open-import-logs --company=… [--older-than-hours=24]` проставляет `finished_at` журналам импорта (`import_log`), открытым дольше порога, без задания в `queued`/`processing` и без lease журнала (`Infrastructure\Lock\CashImportLogLease` — сессионная advisory-блокировка по ID журнала, её держат `ImportBank1CStatementAction` и загрузка выписки банка от `CashFacade::startStatementImportLog()` до `finishStatementImportLog()`/`abandonStatementImportLog()`): время завершения задания (МСК → UTC, не раньше старта), иначе время старта; счётчики не меняются. Dry-run по умолчанию, `--execute` с `--expected-count`, кандидаты под `FOR UPDATE`. `started_at` журнала — UTC (`ImportLogger`), порог считается в UTC.
- Ночной гейт `app:cash:integrity-check` (cron 07:43, read-only): dry-run трёх ремонтов по компаниям из `Infrastructure\Query\CashIntegrityCompaniesQuery` (задания `queued` старше 24 ч; живые транзакции ДДС; журналы без `finished_at` старше 24 ч). Находки — exit 1 и один `error` «Cash integrity check failed» (счётчики по компаниям); Redis очереди недоступен — отдельный `error` «Cash integrity check unavailable».

### Cash: плановые платежи — сопоставление и правила повтора

- MonthPatterns группирует шесть завершённых месяцев факта по статье, направлению, валюте и контрагенту (без него по назначению). Предварительно отмечаются только регулярные расходы за 5–6 месяцев при отклонении суммы не более 10% и даты до 3 дней. Сумма по медиане, при трёх одинаковых последних платежах берётся их сумма за один платёж.
- POST /api/cash/payment-calendar/fill (FINANCE_WRITE, CSRF) — suggest и preview читают снимок, apply заново проверяет прогноз и создаёт PLANNED с источником AUTOFILL. Ключ предложения уникален в компании, external_id хранит UUID запроса. Отмена последней группы через change с проверкой версий. Для preview границы разрыва совпадают с выбранным периодом.
- `CreatePaymentPlanAction` делает `PaymentPlanDTO::$idempotencyKey` (UUIDv7) ID плана: план компании с этим ID уже есть — возвращается он; гонка — через PK, как у ручной транзакции. Без ключа — UUIDv7, повтор не распознаётся. Так же форма движения по фонду (`money_fund_movement[idempotencyKey]`, `FundMovementController::__invoke`) и `CreateMoneyFundMovementAction` (`MoneyFundMovementRepository::findOneByIdAndCompanyId()`).

- Повторная сверка (`PaymentPlanReconciliationQuery`, `ReconcilePaymentPlansAction`) берёт открытые планы и свободные факты одной компании, валюты и направления с одной строкой ДДС. Пары в пределах ±7 дней и 5% при совместимых счёте и контрагенте доступны для подтверждения. Автоматически оплачивается только единственная в обе стороны пара с одинаковыми суммой, заданным счётом, заданным контрагентом и статьёй при дате ±1 день. Отказ и ручная смена разбивки со снятием связи сохраняют ID факта в `payment_plan.rejected_transactions`. Удаление с восстановлением отказом не считается. Явное подтверждение хранится в `payment_plan_match.confirmed`, решения пишутся в аудит.
- После flush планов и импортированных фактов PaymentReconciliationListener группирует изменённые ID по компании и дню. ReconcilePaymentPlansHandler в async_pipeline ждёт завершения внешней транзакции через CashAutoRuleCommitBarrier. Автосверка ограничена переданными ID, ночная охватывает весь период. POST /api/cash/payment-calendar/reconcile требует FINANCE_WRITE и cash_api CSRF. Период до 366 дней, до 1000 строк просмотра и 100 решений, устаревшие ключи дают 409. Команда без --execute возвращает счётчики без ограничения интерфейса.
- Сопоставление факта с планом — в одной валюте: валюта операции любая из `FiatCurrency`, `PaymentPlan::getCurrency()` должна с ней совпасть; сумма и допуск 5% — в минорных единицах этой валюты, курсы не пересчитываются.
- Правка операции (`UpdateCashTransactionAction`, не batch) после пересчёта счёта при смене суммы, валюты, счёта, направления или даты вызывает `PaymentPlanMatcher::releaseIfStale()` (правка описания, статьи, контрагента связь не перепроверяет и заново не сопоставляет — иначе вернулась бы связь, снятая правкой разбивки): под `FOR UPDATE` плана связь проверяется по тем же критериям (направление, счёт, дата ±1 день (±7 дней для явно подтверждённых пар), валюта, сумма в пределах 5%, одна статья, не перевод и не удалена); переставшая подходить снимается, затем `flush()` и `matchForTransaction(skipLockedPlans: true)` заново: держа блокировку снятого плана, кандидатов, занятых другой транзакцией, не ждёт (`FOR UPDATE SKIP LOCKED` в `PaymentPlanRepository::lockIfAvailableForMatch()`), иначе две блокировки планов в произвольном порядке дают дедлок с календарём (`ChangeTimelineAction` блокирует планы по возрастанию UUID). `release()` снимает связь безусловно (изменение состава разбивки, `SaveCashTransactionSplitsAction`). Снятие удаляет `payment_plan_match`, возвращает план из PAID в PLANNED (в обход `transitionStatus()`: оплату отменяет снятие факта) и пишет `audit_log` операции (`paymentPlanMatch`, `paymentPlanStatus`). Обе требуют активной транзакции вызывающего, сами не коммитят.
- Удаление операции (`DeleteCashTransactionAction`, `BulkDeleteCashTransactionsAction`) после пересчёта счёта снимает её связь с планом `PaymentPlanMatcher::releaseForTransactions()` (те же последствия, что у `release()`; планы пакета блокируются по возрастанию UUID, как в календаре). Восстановление (`RestoreCashTransactionAction`, `RestoreCashTransactionsAction`) после пересчёта сопоставляет операцию заново, как при создании; массовое — с `skipLockedPlans: true` и `flush()` после каждой связи: планы берутся в порядке операций, кандидат, занятый календарём в этот момент, не ждётся (операция остаётся без связи, план можно отметить вручную). Связь, оставшаяся у операции, удалённой до 22.12.2026, при восстановлении сохраняется. Массовая команда `app:cash:soft-delete-company-transactions` (DBAL) связи не снимает и не восстанавливает.
- Один план — одно сопоставление: `payment_plan_match` уникален и по `transaction_id`, и по `plan_id` (`uniq_payment_plan_match_plan`). `PaymentPlanMatcher::matchForTransaction()` ранжирует кандидатов (score, разница суммы, разница даты) и берёт первый, для которого `PaymentPlanRepository::lockIfAvailableForMatch()` под `FOR UPDATE` строки плана подтверждает статус `PLANNED`/`APPROVED` и отсутствие сопоставления. Направление должно совпадать, счёт плана может быть пустым или совпадать со счётом факта. После блокировки перечитываются дата, тип, счёт и сумма. Занятый, изменившийся или больше не подходящий план пропускается. Savepoint освобождает его блокировку перед следующим кандидатом. При создании факта пересчёт счёта берёт блокировку раньше сопоставления. Требует активной транзакции вызывающего, сам не коммитит.
- Редактирование статуса перечитывает план под блокировкой и использует общие переходы. Правка плана статус не меняет, при создании без статуса применяется PLANNED. Ручная запись операции и форма плана требуют положительную сумму со шкалой до двух знаков.
- Прогноз по валютам (`PaymentTimelineQuery`, ряды — `ForecastBalanceService::project()`). Для RUB: общий прогноз включает остатки рублёвых счетов и рублёвые планы без счёта либо на рублёвом счёте. При фильтре по рублёвому счёту включаются только его планы. Чужой счёт — 404, при отрицательной сумме в учитываемых планах прогноз недоступен. В одном снимке REPEATABLE READ прошлые дни показывают сумму последних закрытий по счетам на каждый день. С сегодняшнего дня к факту на сегодня добавляются открытые планы DRAFT, PLANNED, APPROVED. Все просроченные платежи вычитаются сегодня один раз, просроченные поступления исключены до переноса. Для будущего периода начальный остаток равен прогнозу накануне. Разрыв учитывается только в выбранном периоде с сегодняшнего дня. Причина недоступности показывается в календаре, строки сохраняются.
- GET `/api/cash/payment-calendar` — остров календаря. Видимый период до 56 дней, счета accounts[] фильтруют планы и факт. currency=ALL (по умолчанию) или код валюты. Ряды по счетам и разрывы валют остаются в исходных единицах. Оценка в RUB по fx_rate на день, входящий остаток прошлого периода по предыдущему дню, после сегодня курс заморожен. Обороты за день оцениваются по валютам с округлением half-up, парная рублёвая сторона задаёт оценку фактического перевода. Разница переоценки с округлением отдельно. Без курса весь ряд валюты исключён из рублёвой оценки, код есть в excluded. Preview принимает viewCurrency, форма — currency и confirmCurrency. Снимок общий, ряды строит ForecastBalanceService, первый разрыв от сегодня до +60 дней. Для полностью прошлого периода обороты фактические, ввод остатков выделен отдельной поправкой.
- POST /api/cash/payment-calendar/preview для move с drag=true, original (текущая дата), ids и versions проверяет один платёж. Ответ day, balances и excluded сравнивает остатки компании, валюты и счёта на первый затронутый день. warning показывает худшее ухудшение отрицательного остатка за расчётный период. Сохранение и отмена через change.
- `/finance/payment-calendar` — React-остров cash-calendar, других страниц плана нет. Из ссылок прежнего списка читаются `from`, `account_id` и `status`. Фильтры строк (направление, статус, поиск по контрагенту, статье и комментарию, оплаченные, перенесённые) хранятся в адресе и не меняют карточки и прогноз.
- Поле `outside` ответа GET — планы видимого периода вне прогноза: отменённые и переводы (`TRANSFER`), с учётом accounts[] и currency. План-перевод можно только отменить (`cancel`) и вернуть отмену, остальные действия — 404. Действие `approve` переводит DRAFT и PLANNED в APPROVED.
- Запись операции, переводов, документов из ДДС и категоризация с проверкой периода берут совместную блокировку строки компании до блокировки источника. Проверка даты использует актуальное значение. Загрузка выписок 1С и BankSync берёт ту же блокировку (`CashFacade::lockFinancePeriodUntilCommit()`) первой в транзакции и не создаёт операции в закрытом периоде. Импорт выписок из файла сохраняет собственный контракт.

- Правила повтора (`PaymentRecurrenceRule`). Неделя или месяц до двух лет, короткие месяцы ограничены последним числом. При создании сохраняется вся серия. Уникальность — правило и неизменяемая original_date. Материализация покрывает также горизонт разрыва. Правка серии сохраняет даты следующих экземпляров и пропускает закрытые.
- POST `/api/cash/payment-calendar/preview` и `/change` требуют FINANCE_WRITE и cash_api. Preview моделирует изменение в памяти. Запись блокирует планы по возрастанию UUID. Ручная оплата не создаёт факт, удаление отменяет. payment_plan_change хранит историю и предыдущее состояние, отмена последнего пакета проверяет автора, компанию, версию и отсутствие сопоставления.

### Cash: HTTP-контракты и восстановление доставки импорта

- Контроллеры Cash — final `__invoke` с constructor injection; общий HTTP-контекст находится в `Cash\Http`, записи/оркестрация — в Actions. `SaveCashflowCategoryAction::createDraft()` и `SaveCashTransactionAutoRuleAction::createDraft()` выдают новые UUIDv7 без записи; существующие ID не преобразуются. `EnqueueCashAutoRulesAction` отправляет существующее `EnqueueAutoRulesForRange` за текущий год, сохраняя режим/инициатора и прежний transport.
- `StartCashFileImportJobAction` проверяет компанию счёта и атомарно сохраняет журнал + queued job, в том числе без confirmation ID. Повтор confirmation возвращает прежнее задание. `DispatchCashFileImportJobAction` отправляет существующее сообщение; TransportException/Redis transport errors оставляют durable queued-намерение и пишет только IDs/класс ошибки. HTTP сохраняет committed_job_id до отправки; повтор подтверждения не создаёт второго job.
- `app:cash:import:recover-delivery [companyId] [--execute]`: по умолчанию dry-run; queued старше 120 секунд; без компании — все подходящие компании. `CashImportDeliveryLock` берёт session advisory lease `cash_import_delivery` по компании до общего снимка очереди, занятые компании пропускаются. `CashFileImportDeliveryQuery` читает keyset-порции 100 с продвижением через пропущенные записи; Redis-проверка одна на запуск для всех кандидатов (два прохода, stream XRANGE по500, delayed ZSCAN COUNT500). Перед отправкой заново проверяются queued/возраст/failed. Сетевой I/O не держит row locks или новую DB-транзакцию. Очередь недоступна — FAILURE без объявления сообщений отсутствующими. processing/done/failed/lost-closed не перезапускаются; дубли безопасно принимает существующий Handler. Команда не включает расписание; production-периодичность/--execute требуют отдельного согласования. Восстановление потерянного processing вне гарантии.
- `CashExceptionListener` обслуживает CashApiExceptionInterface только на `/api/`. Формат `{error:{code,message}}`; `CashTransactionNotFoundException` —404, `CashInvalidCsrfException` —403, `CashDocumentOperationException`/multi-split —422; успех прежний. HTML-маршруты не перехватываются.
- Списки счетов, фондов и файловых профилей используют `CashListPagination` + Pagerfanta QueryAdapter: page=1, limit=50, максимум200; ошибочный параметр/недоступная страница —422. Repository listQuery всегда scoped; сортировка заканчивается ID. Form choices/иерархии/экспорт не обрезаются.

### Cash: страница «Операции ДДС» и JSON API

- `/finance/cash-transactions/` (`CashTransactionIndexController`, `FINANCE_READ`) — оболочка: Twig рисует только
  `<div data-island="cash-transactions">`, Vite entry `cash_transactions_page`. Props: `csrfToken` (`cash_api`),
  `canWrite`, `accounts`, `categories` (дерево с `level` и `flow`), `projectPairs` (проекты с ЦФО для записи), `currencies`, `counterparties` (применённый, даже архивный,
  первым, затем первые 20 неархивных), `reviewOverdueLabel`. Неверный фильтр в адресе — flash и redirect без фильтров.
- Остров держит фильтры, вкладки и страницу в адресе с прежними именами параметров (`dateFrom`, `dateTo`, `accountId`,
  `categoryId`, `includeChildren`, `counterpartyId`, `direction`, `currency`, `amountMin`, `amountMax`, `q`,
  `projectIds`, `centerIds`, `page`): ссылки из отчётов и экспорт работают без изменений, «Назад» — по `popstate`.
  `onlyUnallocated=1` оставляет операции без разбивки или с единственной системной статьёй CF_UNALLOC /
  UNALLOCATED, включая закрытые периоды, кроме связанных переводов. `sort=date|amount`, `dir=asc|desc`
  (по умолчанию date/desc, затем id). Поиск по описанию, контрагенту, ИНН и сумме общий с XLS.
  При выборе статьи `matched_amount` и сортировка суммы учитывают только подходящие части.
  Итоги по валютам исключают ноги CashTransfer. Без фильтра статьи включены операции без разбивки,
  которые отчёт ДДС пропускает. Счётчик очереди учитывает все фильтры кроме самой очереди.
  Ручное назначение статьи из списка, по одной строке и массово, доступно только нераспределённым
  операциям без мультиразбивки и перевода. Массовое подтверждение показывает число назначений
  и пропусков. Назначенная статья меняется в форме операции. Отмена использует previous и expected.
  Меню и окна — состояние React, не Bootstrap JS (`shared/ui/useMenuKeys` перехватывает Esc и стрелки раньше Bootstrap).
- Фильтр `importId` оставляет операции, созданные одной загрузкой (`cash_transaction.import_log_id` → `import_log`). Связь пишут файловый импорт, 1С и `CashFacade::importBankStatementDay(…, $importLogId)`; повторная загрузка её не меняет, у ручных и прежних операций она пуста. `import_log` делит строки источника на `created_count`, `matched_count`, `skipped_duplicates`, `errors_count`, `skipped_count`.
- `GET /api/cash/assignment-queue` (`FINANCE_READ`, `CashAssignmentQueueQuery`) — очередь разнесения по фильтрам списка, кроме `categoryId` и `onlyUnallocated`: сводка, итог загрузки, группы или строки (`tab` = `open|suggested|choice|unavailable`, `view` = `groups|rows`, `group`). Основной статус один — `CashAssignmentStatus`; у неполной разбивки считается только сумма на «Нераспределено». Группа — контрагент, направление, валюта; подгруппа — `CashPurposeKey` и предложенная статья. Предложения правил и ИИ сведены вместе, разные статьи дают `conflict`. Недоступные операции (`locked`, `parts`, `document` — есть документ ОПиУ) идут отдельными подгруппами; в ответе до 50 крупнейших подгрупп контрагента, всего — `subgroups_total`.
- Пакетное назначение статьи (`FINANCE_WRITE`, до 500 операций без статьи; таблицы `cash_assignment_batch`, `cash_assignment_batch_item`, доступ через `CashAssignmentBatchStore`):
  - `POST /api/cash/assignment-batches` — `PrepareCashAssignmentAction`: точный состав, исключения с причинами (`CashAssignmentObstacle`), суммы и отпечаток каждой строки. Чужая операция отклоняет весь запрос. Операции не меняются.
  - `POST …/{id}/confirm` — `ConfirmCashAssignmentAction`: одна транзакция на весь пакет, право, период, статья, состав и отпечатки проверяются заново под блокировками. Расхождение — 409 `cash_assignment_conflict`, `fields` = ID операции → причина, ничего не записано. Повтор с тем же ключом и составом возвращает прежний результат.
  - `POST …/{id}/undo` — `UndoCashAssignmentAction`: только последнее назначение пользователя, целиком; возвращает прежнюю статью и её источник. Останавливают правка, документ ОПиУ, новая связь, закрытый период. ИИ не назначает статью операции, назначение которой человек отменил; задания автоправил и подтверждённые запуски, поставленные до отмены, эту операцию пропускают (`CashAssignmentBatchStore::isUndoneSince()`), поставленные после — работают. Время постановки задания из диапазона (`EnqueueAutoRulesForRange::$createdAt`) — время события, а не разворачивания.
  - `GET …/last` — последнее назначение пользователя.
  - Правило из назначения — `GET /api/cash/auto-rules/form?fromBatch={id}` (`CashAssignmentRuleDraft`): только своё подтверждённое и не отменённое назначение, иначе 404. В условия идут общие для всех операций направление, контрагент и слова назначения платежа, включая номер договора; режим — «Отключено». `source_batch.examples` — операции того же контрагента вне статьи и признак, взял бы их черновик. ID правила = ID пакета (клиент передаёт его как `draft_id`), поэтому правило на пакет одно; `rule_id` есть в ответах пакета. Проверка принимает `draft_id` только своего пакета (отменён или правило уже есть — 404), сохранение перепроверяет отмену под блокировкой компании. Отмена назначения правило не трогает.
- `/finance/cash-transactions/assign` (`CashAssignmentPageController`, `FINANCE_READ`; маршрут `cash_transaction_assign`) — оболочка острова `cash-assignment`, Vite entry `cash_assignment_page`. Адрес держит фильтры списка (кроме статьи), `tab`, `view`, `page`; ссылки ведут из результата импорта (`importId`) и списка операций. Props: `companyId`, `csrfToken` (`cash_api`), `canWrite`, `accounts`, `categories` (только действующие, без «Нераспределено»), `recentCategoryIds`. Ответ очереди с другим `company_id` остров не показывает. Ключ подтверждения один на открытый план: повтор после потерянного ответа идёт с ним же.
  - Порядок блокировок: advisory-ключ компании → компания → пакет → операции по ID. Коммитят сами Action; остатки не пересчитываются.
- JSON API (`Controller/Api/Transaction`, ошибки — `{error:{code,message,fields?}}` через `CashExceptionListener`):

| Маршрут | Доступ | Ответ |
|---|---|---|
| `GET /api/cash/transactions` | `FINANCE_READ` | `{items, total, page, limit, unallocated_total, totals}`; фильтры как у страницы (`includeChildren` — только `1`), `limit` 1–200; ошибка фильтра — 422 `validation_failed` |
| `GET /api/cash/transactions/form` | `FINANCE_READ` | Варианты выбора `CashTransactionType`: счета с валютой, дерево статей с `flow`, проекты, действующие ЦФО, `default_date` |
| `GET /api/cash/transactions/{id}` | `FINANCE_READ` | `CashTransactionCardResponse`: реквизиты, источник, разбивка с путём статей, документы ОПиУ, `pnl`, `transfer_id`, `actions` (решает сервер; `create_document` — то же правило, что `create_from` списка) |
| `POST /api/cash/transactions` | `FINANCE_WRITE` | 201 `{id}`; `idempotency_key` (UUIDv7) = ID операции. Повтор тех же данных — та же операция, другие данные с тем же ключом — 409 `cash_transaction_already_saved` (`CreateCashTransactionByKeyAction`, отпечаток ввода в `raw_data`; коммитит `AddCashTransactionAction`) |
| `PUT /api/cash/transactions/{id}` | `FINANCE_WRITE` | 204; правка целиком через `CashTransactionType`: ошибки полей — `fields` с именами полей формы, пропущенное поле — 422, пустые проект и ЦФО оставляют прежние. Перевод, удалённая, закрытый период — 422 |
| `DELETE /api/cash/transactions/{id}` | `FINANCE_WRITE` | 204; повтор по удалённой — 204 |
| `GET /api/cash/transactions/ids` | `FINANCE_WRITE` | `{total,items?}` без переводов с теми же фильтрами, больше 500 — только total |
| `POST /api/cash/transactions/assign` | `FINANCE_WRITE` | `{field,items:[{id,value,expected}]}` → `{changed,previous:[{id,value}]}`. Для category и counterparty UUID, для project пара `{project_id,center_id}`, null снимает значение. Под блокировками сверяется expected, при конфликте откат всей порции |
| `POST /api/cash/transactions/restore` | `FINANCE_WRITE` | `{ids}` → `{restored}`, правила RestoreCashTransactionAction. Назначение, восстановление и массовое удаление принимают 1–100 операций |
| `POST /api/cash/transactions/bulk-delete` | `FINANCE_WRITE` | `{deleted}`; удалённая, закрытый период, источник взаиморасчёта — 422, ничего не удаляется |
| `GET /api/cash/transactions/{id}/auto-rule` | `FINANCE_READ` | `CashAutoRulePreviewResponse`: `skipped/found/conflict/none`, план по всем полям, совпавшие правила, история назначения и подпись для применения непустого плана |
| `POST /api/cash/transactions/{id}/auto-rule` | `FINANCE_WRITE` | `{ok, changed, message?, rule_name?, stale?}`. Требуется confirmation из GET. План повторно вычисляется под блокировкой операции |
| `PUT /api/cash/transactions/{id}/splits` | `FINANCE_WRITE` | 204; `{rows:[{cashflow_category_id, amount}]}` — разбивка целиком (`SaveCashTransactionSplitsAction`); ошибки строк — `fields` вида `rows[0].amount` |
| `GET /api/cash/transactions/{id}/refunds?page` | `FINANCE_READ` | `{visible, can_link, links, candidates, page, has_more}`; подбор оплат по 30 и только с правом записи |
| `POST /api/cash/transactions/{id}/refunds` | `FINANCE_WRITE` | 204; `{original_id, version}`, `{id}` — возврат. Повтор — без изменений, устаревшая версия — 422 (`LinkCashRefundAction`) |
| `DELETE /api/cash/transactions/{id}/refunds/{originalId}` | `FINANCE_WRITE` | 204; связь под защитой решения или сторно, закрытый период — 422 |
| `GET /api/cash/transactions/{id}/refund-pl` | `FINANCE_READ` | `CashRefundPlResponse`: операции пары с документами, `choices` с влиянием на прибыль, `version` |
| `POST /api/cash/transactions/{id}/refund-pl` | `FINANCE_WRITE` | 204; `{choice, version}`. Повтор решения — без изменений, устаревшая версия — 422 (`DecideRefundPlAction`, коммитит сам) |
| `POST /api/cash/transactions/{id}/create-from` | `FINANCE_WRITE` | `needs_confirmation` / `redirect` / `success`; созданный документ — `document_id` |
| `POST /api/cash/ai-suggestions/{id}/accept`, `…/dismiss` | `FINANCE_WRITE` | `{outcome}` / 204 |
| `GET /api/cash/transactions/audit?page` | `FINANCE_READ` | `{items, total, page, limit}` по 50: `action`, `actor` (e-mail, null — система), `transaction_id`, `diff` как записан |
| `GET /api/cash/transactions/deleted?page` | `FINANCE_READ` | `{items, total, page, limit}` по 50; `transfer_id` — нога перевода, восстанавливается вместе с ним |
| `GET /api/cash/auto-rule-runs` | `FINANCE_READ` | `{items:[{id, confirmed_at}]}` — последние 20 подтверждённых запусков |
| `POST /api/cash/auto-rule-runs` | `FINANCE_WRITE` | `{from, to, mode, accounts, rules}` → 201 `{id}`; сохраняет предпросмотр, операции не меняет. Период до 366 дней |
| `GET /api/cash/auto-rule-runs/{id}?page` | `FINANCE_READ` | `CashAutoRuleRunResponse`: выборка, итоги, причины, операции по 50 (номер за концом — последняя страница). Неподтверждённый предпросмотр — только автору, иначе 404 |
| `POST /api/cash/auto-rule-runs/{id}/confirm` | `FINANCE_WRITE` | `{confirm_replace}` → 204; только автор, повтор досылает ожидающие. Очередь недоступна — 503 `auto_rule_run_dispatch_failed`, состояние запуска не меняется |

- Вкладки `/cash/transactions/audit`, `/finance/cash-transactions/deleted` и `/finance/cash-transactions/auto-rule-apply` — оболочки
  острова `cash-operations-pages` (Twig `cash/transaction/operations_island.html.twig`, Vite entry `cash_operations_pages`, страница —
  `data-page`: `audit`, `deleted`, `auto-rule-apply`). Props всех: `csrfToken` (`cash_api`), `canWrite`; у пересчёта ещё `accounts`,
  `rules` (активные), `defaultPeriod`. В адресе — `page`, у пересчёта `run` (предпросмотр или итог) и `edit` (форма с его выборкой).
  Вкладка «Проверка» — Twig (`transaction/_tabs.html.twig`).
- Страницы одной операции — оболочки острова `cash-operation-pages` (Twig `cash/transaction/operation_island.html.twig`, Vite entry
  `cash_operation_pages`, код — `modules/cash/features/operation`), только GET: `cash_transaction_new` (`data-page` `new`),
  `cash_transaction_show` (`show`), `cash_transaction_edit` (`edit`), `cash_transaction_splits` (`splits`), `cash_refund_pl`
  (`refund-pl`, `FINANCE_READ`). Props: `csrfToken`, `canWrite`, кроме создания — `id`. Чужая операция — 404. Правка перевода ведёт на
  просмотр, разбивка перевода — на сам перевод. Сообщение после перехода между страницами — `shared/lib/nextNotice.ts` (sessionStorage).

- `CashApiCsrfListener`: небезопасный метод маршрута `api_cash_*` (по имени после роутера, не по сырому пути — `%63ash`
  не обходит) без валидного `X-CSRF-Token` (`cash_api`) — 403
  `cash_invalid_csrf`. Чужая операция — 404.

### Cash: страница «Остатки и счета» и JSON API

- `GET /finance/reports/account-balances-structured` (`report_account_balances_structured_index`, `FINANCE_READ`) —
  оболочка React-острова `account-balances` (Vite entry `account_balances_page`). Props: `csrfToken` (`cash_api`),
  `canWrite`, `defaultPeriod`. Период — `from`, `to` в адресе страницы.
- JSON API (`Controller/Api/Accounts`), даты `Y-m-d` включительно, ошибка периода — 422 `validation_failed`:

| Маршрут | Доступ | Ответ |
|---|---|---|
| `GET /api/cash/account-balances?from&to` | `FINANCE_READ` | `AccountBalancesResponse`: `period`, `recalc_from`, `currencies[].{currency,total,accounts[]}` — действующие счета и закрытые с остатком или оборотами, итоги по валютам раздельно |
| GET /api/cash/account-balances/{id}/daily | FINANCE_READ | Дневные остатки и реквизиты без параметров подключения. Последнее известное значение переносится на дни без записи |
| GET /api/cash/account-balances/export | FINANCE_READ | XLSX за тот же период по всем валютам |
| `POST /api/cash/account-balances/recalculate` | `FINANCE_WRITE` | `{from,to}` → 204. Пересчёт регистра всех счетов компании, даты позже сегодня заменяются сегодняшней. Повтор безопасен. Доступен при «только чтение» тарифа |

- GET /api/cash/account-balances возвращает остатки и обороты по валютам. В строках учтены обе стороны собственных переводов, в итоговых оборотах исключены только живые пары cash_transfer внутри компании. difference сверяет изменение с внешними оборотами и сальдо переводов в исходной валюте. Закрытые счета участвуют при наличии остатка или движения. /{id}/daily отдаёт дневной регистр одного счёта, /export строит XLSX из того же отчёта.
- Остатки берутся из регистра `MoneyAccountDailyBalance`, обороты — из операций (с переводами), поэтому строка может не
  сойтись. `accounts[].gap` = на конец − (на начало + поступления − расход), `null` при нуле; `reason`:
  `initial_balance` (начальный остаток введён внутри периода), `before_opening` (операции до его даты), `mismatch`
  (регистр разошёлся с операциями, нужен пересчёт; `amount` — без части, объяснённой первыми двумя причинами).
- `RecalculateAccountBalancesAction` не открывает общую транзакцию: блокировка и commit — на каждый счёт внутри
  `AccountBalanceService::recalculateDailyRange()`.
- Соседняя Twig-страница `/finance/reports/account-balances` и её `POST …/recalc` (модуль Finance) работают отдельно.

### Cash: страницы автоправил и JSON API

- Все страницы раздела — GET-оболочки с прежними маршрутами и правами (`Controller/Transaction/CashAutoRule*Controller`,
  `CashTransactionAutoRuleCandidateController`, `CashMerchantAliasController`): компания — `ActiveCompanyService`,
  правило — `findOneByIdAndCompanyId()` (чужое или неизвестная версия — 404). Twig `cash_transaction_auto_rule/island.html.twig`
  рисует `<div data-island="cash-auto-rules" data-page data-props>`, Vite entry `cash_auto_rules_page`. У всех props
  `csrfToken` (`cash_api`) и `canWrite` (`FINANCE_WRITE`). Модульный гейт требует `FINANCE_READ` на каждой странице.

| Страница (маршрут) | `data-page` | Props |
|---|---|---|
| `/cash-transaction-auto-rules/` (`cash_transaction_auto_rule_index`) | `list` | `categories` (дерево `{id,name,level,parentId}`) |
| `/new`, `/{id}/edit` | `form` | `ruleId?`, `query: {candidate?, fromTransaction?, fromBatch?, exclusion?}` |
| `/{id}/check` | `check` | `ruleId` |
| `/{id}/quality/{revision}/{metric}` | `quality` | `ruleId`, `revision`, `metric` |
| `/quality`, `/quality/operations/{metric}` | `company-quality`, `coverage` | —, `metric` |
| `/candidates`, `/merchant-aliases` | `candidates`, `aliases` | — |

- HTML POST раздела нет: изменения идут только через JSON API `Controller/Api/AutoRule` (ошибки — `{error:{code,message,fields?}}`,
  CSRF — `CashApiCsrfListener`). Чтение — `FINANCE_READ`, запись — `FINANCE_WRITE`:

| Маршрут | Доступ | Назначение |
|---|---|---|
| `GET /api/cash/auto-rules` | R | список с фильтрами, `observation_note`, `can_write` |
| `GET /api/cash/auto-rules/{id}/check` | R | проверка правила на периоде: строки плана, разбивки, алерты |
| `GET /api/cash/auto-rules/{id}/quality/{revision}/{metric}`, `GET …/quality`, `GET …/quality/operations/{metric}` | R | качество версии и компании, операции покрытия |
| `GET /api/cash/auto-rules/candidates` | R | строгие, проверенные кандидаты, предложения ИИ, поиски фраз |
| `POST …/candidates/dismiss`, `POST …/candidates/phrases` | W | отклонение кандидата (идемпотентно), запрос поиска фразы или исключения |
| `GET /api/cash/auto-rules/form` | R | значения формы: `id`, `candidate`, `fromTransaction`, `fromBatch`, `exclusion` |
| `POST …/preview` → `POST …/save` | W | проверка и подпись `confirmation`; сохранение только с подписью, повтор — тот же результат |
| `POST /api/cash/auto-rules/{id}/disable`, `DELETE /api/cash/auto-rules/{id}` | W | отключение, удаление с аудитом |
| `GET …/merchant-aliases`; `POST …/merchant-aliases/preview`, `…/link`, `…/unlink` | R; W | справочник продавцов и его изменения |

### Cash: размещение классов

Куда класть новый класс модуля Cash (раскладка слоёв — `site/src/Cash/README.md`):

| Что | Куда |
|---|---|
| Action сценария | `Application/<Context>/` (Transaction, Transfer, Accounts, Funds, Category, Document, AutoRule, AiCategorization, PaymentPlan, Import) |
| DTO: входы, команды, результаты, данные форм | `Application/DTO/` |
| Read-запросы, отчёты, проекции | `Infrastructure/Query/` |
| Слушатели событий Symfony и Doctrine (`#[AsEventListener]`, `#[AsDoctrineListener]`) | `EventListener/` |
| Новый stateless-сервис | `Application/Service/<Context>/` |
| `Service/` | новое не класть; переносить при касании, кроме защищённого пути 1С и его общих зависимостей (`docs/tasks/cash-context-refactor/protected-paths.txt`) |

### Cash → Analytics: событие `CashTransactionsChanged`

- `App\Cash\Domain\Event\CashTransactionsChanged(string $companyId)` — синхронное
  доменное событие «данные ДДС компании изменились». Отправляется после `flush()` и
  пересчёта остатков из `Add/Update/Delete/RestoreCashTransactionAction`, `BulkDeleteCashTransactionsAction`,
  `CreateCashTransferAction`, `CashTransferLifecycleAction` и
  `SoftDeleteCompanyTransactionsCommand`.
- Подписчик `Analytics\Infrastructure\Cache\InvalidateSnapshotOnCashChangeListener`
  вызывает `SnapshotCacheInvalidator::invalidateForCompanyId()` — версия кэша дашборда
  компании растёт.
- Только для последствий, которые можно потерять: при сбое подписчика кэш истечёт сам.
  Денежные последствия на это событие не вешать.
- Cash не зависит от `App\Analytics` — гейт `test_cash_does_not_depend_on_analytics`
  (`site/tests/Architecture/ModuleBoundaryRules.php`).

### `CashFacade` (`src/Cash/Facade/CashFacade.php`)

```php
// Постраничные справочники Cash для внешних клиентов. Ключ — UUID последней строки.
listExternalAccounts(string $companyId, ?string $search, ?string $afterId, int $fetchLimit): array
listExternalCategories(string $companyId, ?string $search, ?string $afterId, int $fetchLimit): array
// Фактические операции с полным распределением, исключая удалённые. Курсор по дате и ID.
listExternalTransactions(string $companyId, DateTimeImmutable $from, DateTimeImmutable $to, ?string $accountId, ?string $categoryId, ?CashDirection $direction, ?array $after, int $fetchLimit): array

// Загрузка банковской выписки (вызывает BankSync; раздел «BankSync → Cash: загрузка выписки»)
// Чтение: активный денежный счёт компании по id — цель загрузки привязанного счёта банка; иначе null
getStatementImportAccount(string $companyId, string $moneyAccountId): ?StatementImportAccount
// Чтение: активные денежные счета компании в валюте — варианты привязки (по названию; номер — только цифры)
listStatementLinkCandidates(string $companyId, ?string $currency): list<StatementLinkCandidate>
// Признак «выписка по API» (`money_account.bank_api_source`): только внутри транзакции вызывающего, счёт перечитывается под FOR UPDATE; коммитит BankSync (привязка/отвязка/удаление)
markBankApiStatementSource(string $companyId, string $moneyAccountId, string $bankCode): void // чужой счёт — StatementImportTargetNotFoundException
clearBankApiStatementSource(string $companyId, string $moneyAccountId): void // чужой или отсутствующий — без изменений
// Сессионная блокировка импорта в счёт (общая с файлом и 1С); снимает release…
tryLockAccountForStatementImport(string $companyId, string $moneyAccountId): bool
releaseAccountStatementImportLock(string $companyId, string $moneyAccountId): void
// Журнал импорта + lease; коммитит вызывающий
startStatementImportLog(string $companyId, string $source): string
// Счётчики и итог в журнал, finished_at, снятие lease; коммитит вызывающий
finishStatementImportLog(string $companyId, string $importLogId, StatementImportSummary $summary): void
// Только снятие lease, когда EM закрыт сбоем
abandonStatementImportLog(string $importLogId): void
// Совместная блокировка строки компании до commit, первой в транзакции загрузки: закрытие периода ждёт
lockFinancePeriodUntilCommit(string $companyId): void
// Строки дня → ДДС и пересчёт остатков; только внутри транзакции вызывающего, коммитит он
importBankStatementDay(string $companyId, string $moneyAccountId, string $source, BankStatementDayInput $day, ?string $importLogId = null): BankStatementDayResult
findStatementMovements(string $companyId, string $source, array $externalIds): array

// Черновик MCP, без проводки и разбора текста. Доверенный контекст предоставляет MCP.
createMcpCashDraft(CreateMcpCashDraft $command): McpCashDraftResult

// Создать ДДС-транзакцию из внешнего модуля (идемпотентно для внешних источников)
createTransaction(CreateCashTransactionCommand $command): CreateCashTransactionResult

// Атомарно создать перевод между двумя счетами (идемпотентно в пределах компании)
createTransfer(CreateCashTransferCommand $command): CreateCashTransferResult

// Атомарно soft-delete агрегат и обе ноги
deleteTransfer(string $companyId, string $transferId, ?string $actorUserId = null, ?string $reason = null): void

// Атомарно восстановить агрегат и обе ноги
restoreTransfer(string $companyId, string $transferId, ?string $actorUserId = null): void
```

Чтение для дашборда Analytics (этап 7.1 плана Cash). Суммы — decimal string с двумя
знаками; переводы и удалённые операции не входят; период `from..to` по дню
включительно; валюта операции равна `$currency`. Агрегаты считает
`Cash\Infrastructure\Query\CashDashboardQuery`.

```php
// Последняя активность ДДС: max(updatedAt транзакций, occurredAt движений фондов) или null.
// Сейчас всегда null — см. «Находки» в docs/tasks/cash-architecture/plan.md
getLastCashActivityAt(string $companyId): ?\DateTimeImmutable

// Id активных счетов в валюте, по названию
listActiveMoneyAccountIds(string $companyId, string $currency): list<string>

// Сумма остатков счетов на конец дня; пустой список счетов → '0.00'
sumClosingBalancesUpToDate(string $companyId, \DateTimeImmutable $date, list<string> $accountIds): string

// Остаток фондов в валюте на конец дня, в минорных единицах
sumFundBalancesMinorUpToDate(string $companyId, \DateTimeImmutable $date, string $currency): int

// Поступления (только в валюте счёта) — итог и по дням
sumInflowExcludingTransfers(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to, string $currency): string
sumInflowByDayExcludingTransfers(...same): list<CashDailyAmount>

// Расходы со знаком, как хранятся (модуль берёт потребитель) — итог, по дням, CAPEX
sumOutflowExcludingTransfers(...same): string
sumOutflowByDayExcludingTransfers(...same): list<CashDailyAmount>
sumCapexOutflowExcludingTransfers(...same): string

// Модуль расходов по статьям, по убыванию; categoryId = null — «Без категории»
sumOutflowByCategoryExcludingTransfers(...same): list<CashCategoryAmount>

// Сумма разбивок по видам потока
sumNetByFlowKindExcludingTransfers(...same): array{OPERATING: string, INVESTING: string, FINANCING: string}
```

DTO: `CashDailyAmount(date, amount)`, `CashCategoryAmount(categoryId, categoryName, amountAbs)`
в `src/Cash/Application/DTO/`.

Чтение для отчётов Finance (этап 7.2 плана Cash): остатки, обороты, выписка, KPI дашборда.

```php
// Счета компании; $typeFirst — порядок «тип, название», иначе по названию
listMoneyAccounts(string $companyId, bool $activeOnly, ?string $currency = null, bool $typeFirst = false): list<MoneyAccountSummary>

// Остаток на начало дня (входящий этого дня либо исходящий последнего дня до него).
// Ключ — id счёта; счета без строк регистра и чужие счета в ответ не попадают
getOpeningBalancesUpToDate(string $companyId, \DateTimeImmutable $date, list<string> $accountIds): array<string, string>

// Обороты счетов за период в валюте счёта, переводы включены
sumTurnoversByAccount(string $companyId, list<string> $accountIds, \DateTimeImmutable $from, \DateTimeImmutable $to): array<string, array{inflow: string, outflow: string}>

// Валовые обороты по строкам разбивки без переводов и технических статей
sumGrossTurnoverExcludingTransfers(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to, string $currency, ?CashflowFlowKind $flowKind): array{inflow: string, outflow: string}

// Строки регистра остатков за период; пустой $accountIds — все счета компании
listDailyBalances(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to, list<string> $accountIds): list<MoneyAccountDailyBalanceRow>

// Строки выписки: по строке разбивки, транзакция без разбивки — одной строкой.
// $accountId/$categoryId: null, '' и '0' — без фильтра. Фильтр по статье опирается на частичную
// гидрацию разбивок: вызывать один раз на EntityManager (см. «Находки» плана Cash)
listStatementLines(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to, ?string $accountId, ?string $categoryId): list<CashStatementLine>

// Запись: пересчитать регистр ежедневных остатков всех счетов компании за период
recalculateDailyBalances(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to): void
```

Для методов чтения отчётов чужие id счетов и статей не дают ошибки — строки другой
компании просто не попадают в ответ; `\DomainException` бросается только для
неизвестной компании.

Чтение для отчёта ДДС (`Report\Cashflow\CashflowReportBuilder`) и Telegram-сводки
(этап 7.3 плана Cash). `MoneyAccountSummary` с 7.3 несёт `currentBalance`.

```php
// Все статьи ДДС компании в порядке обхода дерева; children — те же объекты, что в списке
getCashflowCategoryTree(string $companyId): list<CashflowCategoryNode>

// Строки отчёта ДДС (строки разбивки, без удалённых) с фильтрами CashflowReportRowFilter
// (охват KPI дашборда, валюта, проекты, ЦФО); порядок строк не задан
listCashflowReportRows(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to, CashflowReportRowFilter $filter): list<CashflowReportRow>

// Входящий остаток каждого счёта на начало дня: строка регистра за день, иначе последняя
// до него (не раньше открытия счёта), иначе входящий остаток счёта. С $currency — счета валюты по названию
getReportOpeningBalances(string $companyId, \DateTimeImmutable $date, ?string $currency = null): list<MoneyAccountOpeningBalance>
// Курсы ЦБ РФ, действующие в периоде (рублей за единицу валюты): установленные в нём и последний до его начала. Справочник общий, компании нет
getFxRateTable(list<string> $currencies, \DateTimeImmutable $from, \DateTimeImmutable $to): FxRateTable
// Иностранные ноги неудалённых кросс-валютных переводов периода с рублёвой суммой парной ноги (фактический курс сделки)
listRubValuedTransferLegs(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to): list<RubValuedTransferLeg>
getGroupReportOpeningBalances(non-empty-list<string> $companyIds, \DateTimeImmutable $date, string $currency): list<MoneyAccountOpeningBalance>

// Подсказки статей ИИ компании, запрошенные с момента: по статусам и решения людей (страница «ИИ» кабинета в админке).
// С $occurredFrom — ещё и число операций без статьи, похожих на перевод собственных средств, с этой даты (в ИИ не отправляются)
getAiSuggestionStats(string $companyId, \DateTimeImmutable $requestedSince, ?\DateTimeImmutable $occurredFrom = null): CashCategorizationStats
```

DTO `MoneyAccountSummary`, `MoneyAccountDailyBalanceRow`, `CashStatementLine`, `CashflowCategoryNode`,
`CashflowReportRow`, `CashflowReportRowFilter`, `MoneyAccountOpeningBalance` — в
`src/Cash/Application/DTO/`; выборки выписки, отчёта ДДС, оборотов по счетам и валовых
оборотов — `Cash\Infrastructure\Query\CashReportQuery`.

Все методы принимают `companyId` и бросают `\DomainException`, если компания или
запрошенная сущность к ней не относится.

Обычные root-категории ДДС хранят собственный `flowKind`; дочерние наследуют
его от root. Обычные категории могут быть дочерними у `CF_OP`, `CF_FIN`, `CF_INV`
или обычной нетехнической категории. `CF_TECH`, `CF_TECH_IN`, `CF_TECH_OUT`, `CF_UNALLOC`
не принимают обычных потомков, а `TECHNICAL` зарезервирован для системных категорий.

**Назначение:** `CashFacade` — единственный публичный контракт Cash-модуля для чтения и записи данных ДДС из других модулей.

Другие модули не должны:
- создавать `CashTransaction` напрямую;
- вызывать `CashTransactionService` и Action'ы записи `Add/Update/Delete/RestoreCashTransactionAction` напрямую;
- делать `persist/flush` `CashTransaction` самостоятельно.

**DTO команды:** `CreateCashTransactionCommand` (`src/Cash/Application/DTO/CreateCashTransactionCommand.php`)
- `companyId`
- `moneyAccountId`
- `direction`
- `amount`
- `currency`
- `occurredAt`
- `description` (`nullable`)
- `counterpartyId` (`nullable`)
- `cashflowCategoryId` (`nullable`)
- `projectDirectionId` (`nullable`)
- `importSource` (`nullable`)
- `externalId` (`nullable`)
- `dedupeHash` (`nullable`)
- `rawData` (`nullable`)
- `responsibilityCenterId` (`nullable`; accepted with `projectDirectionId` only, otherwise `null/null` resolves to the company system pair)

**DTO результата:** `CreateCashTransactionResult` (`src/Cash/Application/DTO/CreateCashTransactionResult.php`)
- `transactionId: string`
- `created: bool`
- `duplicate: bool`

**Side effects:** создание через `CashFacade::createTransaction()` сохраняет все side effects `AddCashTransactionAction`:
- VAT logic;
- project × ЦФО pair resolution through the company-scoped Cash resolver;
- `PaymentPlanMatcher`;
- `ApplyAutoRulesForTransaction`;
- `DailyBalanceRecalculator`;
- событие `CashTransactionsChanged` (сброс кэша дашборда в Analytics).

#### Регистр ежедневных остатков

- `AccountBalanceService` — единственная реализация формулы `opening + inflow - outflow = closing`.
- `DailyBalanceRecalculator` только выбирает счета компании и делегирует пересчёт каноническому сервису.
- `MoneyAccount.openingBalanceDate` — начало расчётного учёта по счёту; более ранние операции остаются в реестре, но не входят в остатки.
- Будущая `openingBalanceDate` запрещена формой счёта и сервисом пересчёта.
- `openingBalance` является остатком на начало `openingBalanceDate`; далее `opening` каждого дня равен `closing` предыдущего дня.
- Soft-deleted операции исключаются. `isTransfer` не влияет на остаток: направление определяется только `INFLOW`/`OUTFLOW`.
- Денежная арифметика выполняется decimal-строками через BCMath; снапшоты создаются непрерывно по календарным дням.
- Методы чтения не запускают пересчёт: снапшоты создаются после изменения счёта, операций, импорта или явной команды пересчёта.
- `SaveMoneyAccountAction` сохраняет счёт, параметры банковской ссылки (`MoneyAccountBankLinkInput`) и пересчитывает остатки одной ORM/DBAL-транзакцией на соединении EM. Общая advisory-блокировка счёта берётся до первого сохранения параметров; ожидающий сохранения сценарий не держит блокировку строки, чтобы не блокировать завершающий пересчёт. После DBAL-пересчёта управляемый счёт обновляется (`refresh`), чтобы следующий ORM flush не затёр баланс.
- Пересчёт одного счёта берёт PostgreSQL advisory lock и перечитывает сохранённые параметры счёта после ожидания; если вызывающий уже открыл транзакцию, сервис её не завершает. Самостоятельный вызов оборачивается в DBAL-транзакцию. Более ранние снапшоты удаляются по актуальной `openingBalanceDate`; формулы не изменены.
- `SaveMoneyAccountAction::createDraft()`, `SaveMoneyFundAction::createDraft()` и `CreateMoneyFundMovementAction::createDraft()` создают новые объекты для существующих entity-bound форм; новые счета/фонды получают UUIDv7. Сумма движения фонда обрабатывается `CreateMoneyFundMovementAction::setAmount()` через общий Money, строка сохраняется до преобразования; пользователь задаётся Action при сохранении.
- `MoneyAccount.currentBalance` пока сохраняется как совместимое поле и обновляется DBAL-запросом до последнего `closing` не позже текущей даты; источником истины остаётся `MoneyAccountDailyBalance`.

**Идемпотентность внешних источников:**
- Для внешних источников нужно заполнять `importSource` и `externalId`.
- Идемпотентность обеспечивается unique constraint `uniq_cashflow_import(company_id, import_source, external_id)`.
- Если запись с тем же `companyId + importSource + externalId` уже существует, `CashFacade` возвращает:
  - `created=false`
  - `duplicate=true`

Важно: одинаковые `amount`/`description`/`occurredAt` **не** являются жёстким ключом дедубликации. Две реальные одинаковые операции разрешены, если `externalId` разный.

**Race-safe поведение:**
- При `UniqueConstraintViolationException` `CashFacade` делает DBAL lookup по:
  - `company_id`
  - `import_source`
  - `external_id`
- Если запись найдена, возвращается duplicate-result (без HTTP 500).

## Модуль Company

CompanyFacade::allocationProjects возвращает дерево с selectable для Deals и Payroll. Дети своей компании исключают выбор родителя, кроме ProjectDirection::CODE_GENERAL. Отчёты и бюджет используют прежние справочники.

POST /api/projects принимает UUIDv7 id, name и необязательный parentId активной компании. FINANCE_WRITE и projects_api обязательны. SaveProjectDirectionAction под блокировкой справочника проверяет цикл и обрабатывает повтор с тем же id.

- `CounterpartyFacade::getLabelsByIds(..., activeOnly: true)` отбирает действующих контрагентов компании. Опция `forShare` блокирует все переданные строки компании, включая архивные, до завершения транзакции вызывающего сценария. `findEntityByIdAndCompany(..., forUpdate: true)` блокирует строку в транзакции вызывающего сценария. Cash использует оба метода для справочника вариантов названий продавцов.

### Аккаунты владельцев

Реестр `GET /api/admin/v1/accounts[/{id}]` доступен администратору. Изменение через PUT требует ROLE_SUPER_ADMIN, токен account_manage, версию и причину. Для links обязательны свежий предпросмотр в той же сессии, состав, число компаний и подтверждение. Привязка идёт порциями по 100 в одной транзакции. Приостановку отличает событие admin_suspend при выключенном outsourcer.

Production Compose включает кабинет через `PARTNER_ACCESS_ENABLED` в PHP-FPM. Для отключения передать 0 при пересоздании PHP-FPM. В приложении без настройки кабинет закрыт. Администратор управляет типом аккаунта через `app:company:outsourcer <owner-uuid> enable|suspend`. Страница `/partners` привязана к пользователю. Маршруты `partner_cash` и `partner_cash_api` заменяют контекст на явное назначение из сессии, не меняя active_company_id. `PartnerAccessFacadeInterface::recordEntry` пишет аудит в транзакции вызывающего после повторной проверки прав. Повтор `POST` с тем же `idempotencyKey` и теми же данными отвечает 200, с другими — 409 `partner_transaction_already_saved`, запись не меняется. Сверяется отпечаток ввода `rawData.partner_entry_fingerprint`, поэтому автоправила и правки клиента на повтор не влияют. Экспорт, обычные API и консолидация не получают делегированных прав.

`GET /api/partners` возвращает доступный пользователю портфель постранично по 50 клиентов, свои компании и согласие. `POST /api/partners/{operation}` проверяет CSRF, роль и актуальность согласия. Руководителю и исполнителю требуется код почты профиля. `partner_challenge` хранит хеш на пять минут и счётчик попыток под блокировкой строки. Подтверждение на восемь часов привязано к сессии, адресу, пользователю и паролю. Входящие приглашения и заявки доступны после подтверждения почты. Старые ссылки с фрагментом поддерживаются. Для предложения от владельца используется `propose`, для отмены — `withdraw`. Руководитель принимает или отклоняет заявку через `approve` или `reject`. Срок заявки ограничен семью днями и сроком согласия. Договор возникает после проверки обеих сторон и всех компаний, исполнителей назначают отдельно. В переключателе меню после подтверждения почты видны только назначенные клиентские компании. Выбор проходит через partner_manage с повторной проверкой доступа и не меняет собственную компанию.

Партнёрский доступ к ДДС. `PartnerAccessFacadeInterface::level(userId, companyId, scopeId, lock)` возвращает AccessLevel по явному назначению в пределах согласия. lock требует открытой транзакции. `PartnerAccessAction` управляет приглашениями на 7 дней, членством, договором (один на клиента), компаниями, назначениями и журналом. При отзыве удаляются договор и зависимые права, журнал остаётся. Прямое членство отдельно.

Команда `app:company:link-accounts` считает компании без связи. `--execute --expected-count=N` сверяет замер и заполняет только отсутствующие связи порциями по 100, включая помеченные к удалению. Для повторного запуска нужен новый замер.

DBAL-таблица `owner_account` имеет общий первичный ключ с владельцем. Флаг `outsourcer` по умолчанию выключен и независим от тарифа. Триггер `company_link_account` в транзакции INSERT компании или изменения user_id создаёт запись владельца и заполняет `companies.account_id`. Для прежних компаний допустим NULL. `account_member` хранит сотрудников без прямых прав на компании.

### Активная компания в legacy-shell

Выбор компании — в шапке `_layout/legacy.html.twig`, данные — Twig `active_company_switch()`
(`Company/Infrastructure/Twig/ActiveCompanySwitchExtension`): список
`CompanyFacade::listAccessibleCompaniesForUser()` (свои и те, где пользователь активный участник;
при обоих видах — группы «Мои компании» / «Участник»), выбранная — результат
`ActiveCompanyService::getActiveCompany()`, а не id из сессии. Одна компания — название без списка,
ни одной — ссылка «Создать компанию»; у партнёра с клиентами форма остаётся всегда (её читает
React-остров `partner_switcher`, группу варианта — из `data-group`). Замену недоступной компании из
сессии `ActiveCompanyService` отмечает в сессии, первая legacy-страница показывает уведомление и снимает
метку (переживает редирект и XHR). `POST /company/active` (`company_set_active`) принимает ту же
политику — `CompanyFacade::userHasAccess()`, иначе 404 (в том числе не UUID), и пишет в сессию
канонический UUID; `returnTo=company_edit` ведёт в форму только своей компании. CSRF — `_token` с id
`company_set_active`: поле формы в шапке, остров партнёра берёт его из этой формы, «Мои компании» в
портфеле — из `data-switch-csrf`; неверный токен — компания прежняя, flash и возврат на страницу.

Страница привязана к своей компании. Shell пишет активную компанию в `data-page-company`, а
`assets/page_company.js` (entry `legacy_app`) называет её в каждом изменяющем запросе к сайту: поле
`_page_company` POST-формы (событие `formdata`, в том числе `new FormData(form)`) или заголовок
`X-Page-Company` у `fetch`. До загрузки модуля запрос уходит без неё. Новым формам и `fetch` ничего добавлять не нужно; запрос в обход обоих
(XHR, `sendBeacon`) должен ставить заголовок сам. `Company/Infrastructure/Http/StalePageWriteSubscriber`
(`KernelEvents::REQUEST`, firewall `main`) сверяет её с активной и снимает поле до контроллера. Не совпала
(переключение в соседней вкладке, отзыв доступа) — запрос не выполняется: форме 303 на `/` с сообщением,
скрипту (XHR, JSON, `/api/`, `Sec-Fetch-Dest` не `document`) 409 `company_changed` или
`active_company_replaced`, который `page_company.js` показывает плашкой. Запрос без компании страницы
отклоняется, только пока не снята метка замены; страница, скачанная скриптом, метку не снимает. Это
защита от ошибки, а не проверка доступа: доступ по-прежнему определяет активная компания.
Не сверяются маршруты, не зависящие от активной компании, — `EXPLICIT_COMPANY_ROUTES`; новый такой
маршрут добавлять туда, иначе со страницы другой компании он недоступен. Экраны `partner_cash`
`data-page-company` не имеют: компания у них в пути.

### `CompanyFacade` (`src/Company/Facade/CompanyFacade.php`)

```php
// Создать пользователя-владельца, компанию и активного CompanyMember OWNER.
// Используется внешними модулями, включая Admin, вместо прямого вызова Company Service/Application.
createOwnerAccount(string $email, string $plainPassword, string $companyName, BusinessProfile $businessProfile = BusinessProfile::DEFAULT): Company

// Найти компанию по внутреннему UUID
findById(string $companyId): ?Company

// Глобальное разрешение публичного ID; само по себе не предоставляет доступ к данным.
findByPublicId(int $publicId): ?Company

// Только фактический владелец companies.user_id; роли участника и admin.write не подходят.
isOwner(string $companyId, string $userId): bool

// ID всех активных компаний (без помеченных к удалению)
// @return list<string>
getAllActiveCompanyIds(): array

// ID компаний, помеченных владельцем к удалению: фоновые задачи их пропускают
// (напоминания биллинга). Только чтение.
// @return list<string>
getDeletionRequestedCompanyIds(): array

// Компании по списку ID как простые DTO-массивы
// @param list<string> $companyIds
// @return list<array{id: string, name: string}>
getCompaniesByIds(array $companyIds): array

// Контрагент строго в рамках компании — защита от обращения к чужим данным по id
findCounterpartyByIdAndCompany(string $counterpartyId, string $companyId): ?Counterparty
// Проект строго в рамках компании; невалидный UUID или чужая компания — null
findProjectDirectionByIdAndCompany(string $projectDirectionId, string $companyId): ?ProjectDirection

// Компании, доступные пользователю: которыми он владеет либо в которых
// состоит активным CompanyMember; помеченные к удалению не входят. Для выбора компании при межкомпанийных
// операциях (например, импорт справочников).
// @return list<array{id: string, name: string}>
listAccessibleCompaniesForUser(string $userId): array

// ID компаний, которыми пользователь владеет (без членства); не UUID → []. Billing: пробный период — один на владельца.
// @return list<string>
ownedCompanyIds(string $userId): array

// Владелец компании либо активный CompanyMember — иначе доступа нет.
userHasAccess(string $companyId, string $userId): bool

// Пользователь с таким id существует (без проверки доступа к компании); не UUID → false.
userExists(string $userId): bool

// Системный проект «Основной» (PROJECT_GENERAL, иначе по имени) — для документов без проекта.
findDefaultProjectDirection(string $companyId): ?ProjectDirection

// Проекты компании для пикера в формах с legacy-ассоциацией ProjectDirection:
// $treeOrder — обход дерева, иначе по названию.
listProjectDirectionEntities(string $companyId, bool $treeOrder): list<ProjectDirection>

// Проекты компании в порядке дерева для отчётов и фильтров чужих модулей;
// level — 1 у корня. Нет компании — пустой список.
listProjectDirections(string $companyId): list<Application\DTO\ProjectDirectionDTO(id, name, level)>
```

`Shared\Form\Type\ProjectDirectionPickerType` с этапа 7.5b плана Cash — `ChoiceType`
(не `EntityType`): список проектов передаётся опцией `choices` (из
`listProjectDirectionEntities`), значения — id, опция `class` оставлена для совместимости
и принимает только `ProjectDirection`. Тема — `project_direction_picker`.

`Company::getPublicId(): ?int` — постоянный публичный номер, `null` до первого flush.
PostgreSQL выдаёт номер из `companies_public_id_seq` (INTEGER, начало 100000, NO CYCLE);
существующие компании получают backfill при добавлении колонки. UNIQUE + NOT NULL,
постоянный DB default сохраняет совместимость старых INSERT. ORM получает значение
после INSERT, не пишет его при UPDATE; setter отсутствует. UUID и внешние ссылки
остаются прежними. Пропуски последовательности допустимы, удалённые номера не выдаются
повторно; после публикации номеров откат только forward-fix.

### Справочник проектов (`Company`)

`ProjectDirection` хранит необязательные `code` (до 15 символов, верхний
регистр, `[A-Z][A-Z0-9_]{0,14}`) и многострочное `description` (до 300
символов). Заполненный код уникален внутри компании. `systemCode` определяет
системный проект и сохраняется при его редактировании.

JSON v1 содержит `version`, `companyId`, `projects` с полями `id`, `name`,
`code`, `description`, `sort`, `parentId`. Импорт обновляет проекты по UUID,
добавляет новые UUID из файла и сохраняет отсутствующие в файле проекты.
Внешние ссылки, правила выбора проекта по умолчанию и связи с ЦФО сохраняются.

Создание, редактирование, удаление и подтверждение импорта берут одну
транзакционную advisory-блокировку `project_directions:<companyId>`.
Успешная запись меняет `companies.project_direction_revision` в той же
транзакции. Предпросмотр читает ревизию и строки одним SQL-снимком.
Подтверждение сравнивает ревизию под блокировкой и повторяет проверку
итогового дерева до первой записи. Форма редактирования передаёт ревизию
открытого справочника. При конфликте правки сохраняются в форме для сверки.

`GET /project-directions/export` требует `finance.read`. Предпросмотр на
`/project-directions/import` и подтверждение на
`POST /project-directions/import/confirm` требуют `finance.write`; оба POST
проверяют CSRF. Redis хранит проверенные поля JSON и ревизию до 15 минут.
Для каждой сессии, пользователя и компании действует последний успешный
предпросмотр. Подтверждение забирает его один раз. Перед декодированием
проверяется сложность структуры JSON. При массовых ошибках показаны первые 100.

Экран `GET /project-directions/copy` и оба POST (`copy/preview`,
`copy/confirm`) требуют `finance.write` в активной компании. Оба POST
проверяют CSRF и `finance.read` в источнике. Одноразовый предпросмотр
хранится в Redis 15 минут с привязкой к пользователю, сессии и паре компаний.

Межкомпанийное копирование сохраняет в `project_direction_copy_mappings`
одну запись на пару (проект источника, компания-получатель). Внешние ключи
связывают её с обоими проектами и удаляют соответствие при удалении любого
из них. Системные проекты сопоставляются по `systemCode`. Запись добавляет
только новые проекты и связи, сохраняя поля и родителей существующих проектов.

`CopyProjectDirectionsAction` берёт блокировки обоих справочников в порядке
UUID. Подтверждение сравнивает обе ревизии, заново строит план и проверяет
коды и дерево. Пакетная запись проектов, соответствий и новой ревизии
получателя выполняется в одной транзакции.

### Справочник контрагентов (`Company`)

`CounterpartyFacade` (`src/Company/Facade/CounterpartyFacade.php`) — единственная точка
доступа соседних модулей к справочнику **для форм**:

```php
// Варианты выбора как DTO: Entity чужого модуля в формы не попадает.
// Архивные не предлагаются, но уже выбранный архивный остаётся (keepId).
// @return list<CounterpartyChoiceDTO>  id, name, inn, kpp, isArchived, displayName, type, shownName(), label()
// label() и data-name пикера — по shownName() = displayName ?? name
getSelectable(string $companyId, ?string $keepId = null): array

// Ключ сопоставления карточки по тем же правилам, что у CounterpartyNameNormalizer.
normalizedNameParts(string $name): array // core, legalFormHint
// Блокирует и перечитывает карточку компании. Совпавший ИНН допускает повтор;
// чужой ИНН или изменённое название возвращают false. КПП сохраняется.
// Транзакция и flush — в AssignIntragroupTaxIdAction.
assignMissingInn(string $companyId, string $counterpartyId, string $expectedName, string $inn): bool

// Контрагент строго в рамках компании — для форм, которым нужна сама сущность.
findEntityByIdAndCompany(string $counterpartyId, string $companyId): ?Counterparty

// Для импортов ДДС (этап 7.5 плана Cash): контрагентов ищет и создаёт Company, импорт
// только кэширует. Создание — persist() без flush, flush за вызывающим Action/Handler.
// ИНН из списка, которые у компании уже заведены (как хранятся).
findExistingInns(string $companyId, list<string> $inns): list<string>
findOrCreateByInn(Company $company, string $inn, CounterpartyName $name, CounterpartyType $type): Counterparty
// По нормализованному названию (ядро + подсказка ОПФ), как CounterpartyRepository::findOneByNormalizedName.
findOrCreateByNormalizedName(Company $company, CounterpartyName $name, CounterpartyType $type): Counterparty
```

`CounterpartyChoiceDTO` с 7.5 несёт `type` (`CounterpartyType`): его читает пикер
контрагента в строке фильтров операций ДДС.

Выбор контрагента в формах — только через `CounterpartyPickerType`
(`src/Company/Form/Type/CounterpartyPickerType.php`): `company_id` обязателен и
проверяется как UUID, поэтому tenant-фильтр нельзя забыть; `choices` — полный
company-scoped список, он же no-JS fallback и граница допустимых значений при submit;
`value_type: 'entity'` подключает `CounterpartyEntityTransformer` (id ↔ Entity) для
форм, привязанных к сущности. Разметка — `templates/form/counterparty_picker_theme.html.twig`,
поиск — `assets/counterparty_picker.js` через `GET /api/counterparties/search`.
`EntityType` с `Counterparty` в проекте больше не используется.

Вне форм `CounterpartyRepository` пока импортируется напрямую из `DealManager`,
`CreatePLDocumentAction`, `FinanceFacade` — остаток
долга, отдельная задача.

Раздел «Контрагенты» — остров `counterparties` (`assets/react/modules/company/features/counterparties`) в оболочке
`templates/counterparty/page.html.twig`; контроллеры страниц — `Company/Controller/Counterparty`, API —
`Company/Controller/Api/Counterparty`, оба префикса в `ModuleAccessMap` — `FINANCE`. CSRF (`X-CSRF-Token`, id
`counterparties_api`) и формат ошибок `{error:{code,message,fields?}}` — `CounterpartyApiSubscriber` по префиксу маршрута
`api_counterparties_`.

| Endpoint | Право | Контракт |
|---|---|---|
| `GET /api/counterparties` | `FINANCE_READ` | `q`, `type`, `show_archived`, `page`, `limit` (1–200, обычно 50) → строки, `total`, `archivedCount`. Страница дальше последней заменяется последней, `page` в ответе — показанная |
| `GET /api/counterparties/{id}` | `FINANCE_READ` | строка списка: `shownName`, исходное `name`, `manualName`, `suggestion`, реквизиты, `archived` |
| `POST /api/counterparties` | `FINANCE_WRITE` | `id` — UUIDv7 от клиента, ключ повтора: повтор — тот же контрагент, другие данные — 409 `counterparty_already_saved`; занятый ИНН — 422 у поля `inn`. Коммитит `SaveCounterpartyAction` |
| `PUT /api/counterparties/{id}` | `FINANCE_WRITE` | все поля обязательны, `id` в теле — null |
| `POST …/{id}/archive`, `…/{id}/unarchive` | `FINANCE_WRITE` | 204, повтор ничего не меняет (`ArchiveCounterpartyAction`) |
| `POST` / `DELETE …/{id}/display-name` | `FINANCE_WRITE` | применить предложенное название / вернуть исходное; неприменимо — 422 |
| `GET` / `POST /api/counterparties/display-names/normalize` | `FINANCE_WRITE` | предпросмотр / запись названий по правилам; ручные не меняются |

Название контрагента разделено на три роли и записывается только целиком:

```php
// src/Company/Domain/ValueObject/CounterpartyName.php — immutable VO
// display        — как ввёл пользователь: 'ООО "Ромашка"'
// legalFormHint  — разобранная ОПФ: 'ООО' | null. АРТЕФАКТ РАЗБОРА СТРОКИ,
//                  не правовой статус: не показывать пользователю, не ветвить
//                  бизнес-логику. Статус — CounterpartyType и длина ИНН.
// core           — нормализованное название для поиска и сравнения: 'РОМАШКА'
//
// Конструктор приватный: создать VO можно только нормализатором.

// src/Company/Domain/Service/CounterpartyNameNormalizer.php
// Чистый детерминированный сервис, единственная точка нормализации.
normalize(string $rawName): CounterpartyName

// Entity Counterparty: name/legalFormHint/nameCore пишутся только вместе
rename(CounterpartyName $name): void          // + touch updatedAt
refreshNormalizedName(CounterpartyName $name) // backfill: updatedAt не меняется
assignTaxIds(?string $inn, ?string $kpp)      // КПП без ИНН — исключение
hasInconsistentLegalFormHint(): bool          // диагностика: 'ИП' + 10-значный ИНН
effectiveLegalFormHint(CounterpartyName): ?string  // подсказка после кросс-проверки по ИНН
// assignTaxIds() сам сбрасывает 'ИП' при 10-значном ИНН — инвариант держится
// во всех путях записи, включая импорт 1С
belongsToCompany(string $companyId): bool     // IDOR-guard
archive(): void / restore(): void
// setName/setInn/setCompany/setIsArchived/setUpdatedAt удалены намеренно

// src/Company/Application/SaveCounterpartyAction.php
// Создание и изменение записи справочника (нормализация, проверка ИНН,
// сброс несогласованной подсказки ОПФ с логом warning). $id — id нового контрагента, null — назначить.
__invoke(Company $company, CounterpartyFormData $data, ?Counterparty $counterparty = null, ?string $id = null): Counterparty

// src/Company/Application/BackfillCounterpartyNamesAction.php
// Идемпотентный пересчёт производных полей; updatedAt не трогает.
// CLI: app:counterparty:backfill-names [--dry-run] [--report-company-id] [--similarity]
__invoke(bool $dryRun): CounterpartyBackfillResult

// Отображаемое название — производное от name (docs/plan/counterparty-display-name.md).
// Сырое name и импорт не меняются; показ — displayName ?? name (этап 5).
// src/Company/Domain/Service/CounterpartyDisplayNameFormatter.php — чистые правила,
// null = «не уверен, показывать name»; RULES_VERSION поднимать при смене результата.
format(string $rawName): ?string

// Entity Counterparty: displayName / displayNameSource (CounterpartyDisplayNameSource:
// auto | manual) / displayRulesVersion
setManualDisplayName(string $name): void  // правка пользователя, главнее правил; + touch
// rename() поля отображаемого названия не трогает. После реального переименования
// SaveCounterpartyAction сбрасывает авто-название условным UPDATE (CounterpartyDisplayNameWriter::
// resetAuto(), manual не трогает) — сброс в памяти по устаревшему снимку затёр бы flush'ем ручное,
// записанное «Применить» параллельно
// «Применить» / «Вернуть исходное» в списке — Apply/ResetCounterpartyDisplayNameAction, запись
// manual условным UPDATE (writeManualIfUnchanged / resetManual); условия показа —
// CounterpartyDisplayNameSuggestion

// src/Company/Application/RefreshCounterpartyDisplayNamesAction.php
// Пересчёт: CounterpartyDisplayNameBacklogQuery (скалярные порции по id; companyId = null — все
// компании, только CLI; companyId — одна компания) + CounterpartyDisplayNameWriter::writeAutoIfUnchanged()
// — условный UPDATE (name не изменился, источник не manual, версия правил ещё не текущая):
// параллельная правка пользователя не перезаписывается, параллельный повтор не пишет дважды.
// updatedAt не меняется; идемпотентно. Транзакции нет: каждый UPDATE независим (autocommit),
// обрыв посередине оставляет согласованное состояние, повтор дописывает остаток.
// CLI: app:counterparty:refresh-display-names [--dry-run] [--samples=50, только с --dry-run]
// Кнопка «Нормализовать названия» в списке: PreviewCounterpartyNamesController / NormalizeCounterpartyNamesController
// (FINANCE_WRITE, активная компания; предпросмотр — dry-run, «Применить» — запись)
__invoke(bool $dryRun, int $sampleLimit = 50, ?string $companyId = null): CounterpartyDisplayNameRefreshResult

// src/Company/Infrastructure/Query/CounterpartySearchQuery.php — DBAL, скаляры
// Цифры → префикс по inn; иначе nameCore префикс + similarity(nameCore) > 0.3.
// Всегда company_id и is_archived = false, LIMIT 20.
search(string $companyId, string $query, int $limit = 20): array

// src/Company/Infrastructure/Query/CounterpartyDuplicateCandidatesQuery.php
// Только отчёт, ничего не меняет. ОПФ обязана совпадать: ООО и АО с одним
// названием — разные юрлица.
findSimilarNamePairs(float $threshold = 0.6, ?string $companyId = null): array
findSameInnGroups(?string $companyId = null): array
findInvalidInnRows(?string $companyId = null): array

// src/Company/Repository/CounterpartyRepository.php
findSelectableByCompany(string $companyId, ?string $keepId = null): array // архивные скрыты, выбранное остаётся
findOneByIdAndCompany(string $id, string $companyId): ?Counterparty
findOneByNormalizedName(string $companyId, string $nameCore, ?string $legalFormHint): ?Counterparty
findOneByInn(string $companyId, string $inn, ?string $exceptId = null): ?Counterparty
findAllForBackfill(): iterable
```

Публичный endpoint: `GET /api/counterparties/search?q=` — автокомплит,
companyId только из сессии, ответ `[{id, name, displayName, inn, kpp, type}]` без пагинации;
`name` — сырое, `displayName` — отображаемое или `null` (с 14.10.2026, этап 5
`docs/plan/counterparty-display-name.md`; показывать `displayName ?? name`).
`legalFormHint` в ответе намеренно отсутствует.
Режим `?ids=id1,id2` того же маршрута возвращает объект id → подпись для первых пяти ключей. Только активные контрагенты текущей компании, тот же контроль доступа.

`name_core` в БД пока nullable: `SET NOT NULL` — contract-миграцией после
backfill на PROD (`docs/tasks/counterparty-name-normalization/plan.md`).

### `FinancialResponsibilityCenterFacade` (`src/Company/Facade/FinancialResponsibilityCenterFacade.php`)

```php
// Активные ЦФО компании как scalar DTO для форм и соседних модулей.
// @return list<FinancialResponsibilityCenterDTO>
getActiveChoices(string $companyId): array

// Один ЦФО с обязательной проверкой company boundary.
// DTO содержит optimistic-lock version для последующей записи.
findByIdAndCompany(string $id, string $companyId): ?FinancialResponsibilityCenterDTO

// ЦФО компании (включая архивные) одним запросом; чужие id отбрасываются.
// @param list<string> $ids  @return list<FinancialResponsibilityCenterDTO>
getByIds(string $companyId, array $ids): array

// Названия ЦФО компании (включая архивные) одним запросом; чужие id отбрасываются.
// @param list<string> $ids  @return array<string, string> id => name
getNamesByIds(string $companyId, array $ids): array

// Системная пара PROJECT_GENERAL × CFO_GENERAL компании как scalar DTO.
findGeneralPair(string $companyId): ?FinancialResponsibilityCenterProjectDTO

// Один company-scoped snapshot всех активных разрешённых пар для batch planning.
// @return list<FinancialResponsibilityCenterProjectDTO>
getActivePairs(string $companyId): array

// Проверка разрешённой пары project × ЦФО в рамках компании.
isProjectAllowed(string $companyId, string $projectDirectionId, string $responsibilityCenterId): bool

// @return list<string> project direction IDs
getAllowedProjectIds(string $companyId, string $responsibilityCenterId): array
```

Внутреннее управление справочником выполняют company-scoped Actions:

- `CreateFinancialResponsibilityCenterAction` — создаёт обычный ЦФО с автоматически сгенерированным стабильным кодом;
- `UpdateFinancialResponsibilityCenterAction` — изменяет имя/сортировку с expected version;
- `ArchiveFinancialResponsibilityCenterAction` — архивирует обычный ЦФО с expected version;
- `ConfigureFinancialResponsibilityCenterProjectsAction` — атомарно заменяет разрешённые проекты, повышает версию ЦФО и не позволяет удалить системную пару.

Actions не являются публичным cross-module API; соседние модули используют только facade/DTO.

Защищённый справочник доступен существующим пользователям через `Справочники → ЦФО` (`/financial-responsibility-centers/`). Twig-контроллеры явно ограничивают каждое чтение активной компанией и передают изменения существующих записей в Actions с expected version. Основные данные и разрешённые проекты сохраняются отдельными POST-формами, чтобы конфликт одной операции не приводил к частичному применению другой. Проекты передаются в форму по UUID, а отображаются полным путём по дереву, поэтому совпадающие названия не скрывают допустимые пары. Системный ЦФО отображается в списке, но не может быть переименован или архивирован; его системную пару нельзя снять.

### Company: налоговый профиль (`company_tax_profiles`)

- `CompanyTaxProfile`: `companyId`, `TaxRegime` (ОСНО, УСН, АУСН, ПСН, ЕСХН),
  `VatMode` (без НДС, УСН 5%, УСН 7%, общие ставки), `validFrom` — 1-е число
  месяца или `null` (начальный профиль, «с начала учёта»). Допустимые сочетания —
  `TaxRegime::allowedVatModes()`, проверяются в конструкторе и `change()`.
  Unique `(company_id, valid_from) NULLS NOT DISTINCT` и CHECK «1-е число» — в
  миграции `Version20261101120000`. Подвид УСН не хранится.
- `taxRatePercent` (`tax_rate_percent NUMERIC(5,2) NULL`, CHECK 0…100,
  `Version20261117210000`) — ставка налога режима (УСН 6/15, АУСН 8/20), вводит
  владелец; необязательна при любом режиме, `null` — не задана. Отдаётся в
  `CompanyTaxProfileDTO::$taxRatePercent`, читает переменная `TAX_RATE` формул ОПиУ.
  Повторное сохранение того же месяца заменяет период целиком, включая ставку.
- Профиль на дату — последний датированный с `validFrom ≤ календарной даты`
  (в часовом поясе переданной даты), иначе начальный, иначе `null`.
- `CompanyTaxProfileFacadeInterface::taxProfileOn(string $companyId,
  DateTimeImmutable $date): ?CompanyTaxProfileDTO` — чтение для других модулей
  (`VatPolicy`, строка режима в шапках отчётов ДДС и ОПиУ через Twig
  `active_company_tax_profile()`).
- `Company\Facade\VatRatesByMonth::rates(companyId, from, to): array<Y-m, int>` — ставка НДС по месяцам
  периода (профиль на первый день месяца в периоде, 0 — без НДС); читают `MarketplaceEconomics` и
  `MarketplaceAnalytics`.
- Запись: `SaveCompanyTaxProfileAction` (upsert по `(company, validFrom)`, повтор
  того же месяца меняет тот же период) и `DeleteCompanyTaxProfileAction` —
  транзакцией владеют сами, под `pg_advisory_xact_lock(hashtextextended(
  'company_tax_profile:'||companyId))`. При создании компании начальный профиль
  пишет `CompanyTaxProfileWriter::upsert()` (только persist) в транзакции
  `CompanyController::new`. Меняет только владелец компании (`/company/{id}/tax-profile`).
- Сохранённые операции при смене профиля не пересчитываются.
- `companies.tax_system` удалено (`Version20261101180000`): значение перенесено
  в начальный профиль; `down` восстанавливает колонку из начального профиля
  (сочетания вне старого enum — `NULL`).
- Откат миграции (`DROP TABLE`) возвращает состояние до неё, но теряет периоды,
  сохранённые после деплоя; `tax_system` к тому времени устаревает.

### Company: группа консолидации (`company_consolidation_member`)

- Одна таблица: `company_id` PK, `head_company_id`, `created_at`. FK обоих столбцов на
  `companies` с `ON DELETE CASCADE` — в миграции `Version20261117150000`. У головной компании
  своя строка, в которой `head_company_id = company_id`. PK держит инварианты: компания входит
  не больше чем в одну группу, головная не участник чужой группы, участник не головная.
- `ConsolidationGroupFacadeInterface`:
  - `headOf(string $companyId): ?string` — головная компания группы (для головной — она сама,
    вне группы — `null`);
  - `members(string $headCompanyId): list<string>` — все компании группы, головная первой;
    пусто, если компания не головная.
  - `lockedHeadOf(string $companyId): ?string` — то же, что `headOf()`, но из БД и под
    блокировкой кабинета владельца до конца транзакции вызывающего; брать первой, до блокировок
    своего модуля.
  - `headsOf(list<string> $companyIds): array<string, string>` — головные одним запросом
    (ночная проверка): companyId => headCompanyId в порядке входа, вне группы — нет ключа.
  Дерево ДДС головной компании — эталон группы (задача `cashflow-group-chart`).
- Запись: `ConfigureConsolidationGroupAction(headCompanyId, ownerUserId, enabled, memberIds)` —
  транзакцией владеет сам, под `pg_advisory_xact_lock(hashtextextended(
  'company_consolidation:'||ownerUserId))`. Выключение удаляет группу целиком, включение
  заменяет состав. Головная компания и участники — только компании этого владельца. Отказ —
  `InvalidConsolidationGroupException`, данные не меняются. Меняет только владелец, в блоке
  «Консолидация» настроек компании (`POST /company/{id}/consolidation`). Участнику блок
  показывает его группу без формы.

### Company: общий минимальный остаток

- `Company.minimumBalance` хранится как embedded shared `Money` и по умолчанию
  равен `0 RUB`. Значение не может быть отрицательным.
- Это общий порог для сводного графика компании. Существующий
  `MoneyAccount.minimumSafeBalance` остаётся отдельным account-level полем и
  автоматически в общий порог не агрегируется.
- Порог сравнивается с остатком только при совпадении валют; автоматической
  FX-конвертации нет.

### Онбординг компании: `CompanyCreatedEvent` и дозаполнение

Стартовые данные новой компании заводят модули-подписчики; Company о них не знает.
`App\Company\Event\CompanyCreatedEvent(companyId, businessProfile)` диспатчат оба пути создания
(`CompanyController::new` и `CreateCompanyOwnerAccountAction` — регистрация и админка) после
flush внутри `wrapInTransaction`: сбой любого подписчика откатывает компанию целиком.

Шаблоны выбираются по профилю через реестры `finance.pl_templates` и `balance.structure_templates`
(`config/services.yaml`): у каждого профиля запись, профиль без своего шаблона указывает на
маркетплейсный явно. Шаблоны: `MARKETPLACE` — `pl_templates/marketplace.json` (72 статьи, CM1–CM4, ДРР),
`templates/marketplace.yaml` (33 статьи); `UNIVERSAL` — `pl_templates/universal.json` (43 статьи, версия 4: выручка,
себестоимость, валовая прибыль и маржа, косвенные расходы с группой «Помещения и производство», одна статья «Сервисы и
подписки» (административные), EBITDA, «Штрафы, пени и разовые убытки» (`BELOW_EBITDA_OTHER_EXPENSE`) ниже EBITDA,
чистая прибыль; «Фото, видео, дизайн» — только в расширении маркетплейса),
`templates/universal.yaml` (31 статья — без расчётов и складов маркетплейсов). Код статьи значит одно и то же во всех шаблонах:
ОПиУ — тип, поток, формат, код родителя; Баланс — сторона, вид, код родителя, статья счёта.
Согласие держит `tests/Integration/Onboarding/TemplateRegistryTest`. В обоих ОПиУ «Расходы ниже EBITDA»
(`BELOW_EBITDA_TOTAL`) включают амортизацию (`BELOW_EBITDA_DEPRECIATION`) и налог на прибыль
(`BELOW_EBITDA_PROFIT_TAX`).

Профиль бизнеса — `Company::$businessProfile`, enum `App\Company\Enum\BusinessProfile`
(`MARKETPLACE` «Маркетплейсы и e-com», `UNIVERSAL` «Базовый»; `DEFAULT = MARKETPLACE`, колонка
`companies.business_profile`, у компаний до появления профиля — `MARKETPLACE`). Выбирается
при создании: вопрос «Как вы продаёте?» при регистрации (не по приглашению), в `/company/new`
и в создании аккаунта в админке — общий тип поля `Company\Form\BusinessProfileType`; без
значения или с пустым — `DEFAULT`, неизвестное значение — ошибка формы. Меняется в настройках
компании (`/company/{id}/edit`, опция формы `business_profile_help`): справочники не меняются,
запрос без поля профиль не сбрасывает (значение по умолчанию — текущий), смена — INFO-лог.

Ночная проверка справочников — `app:directories:integrity-check` (Company, только чтение, cron
07:37): `Company\Event\DirectoryIntegrityCheckEvent` со списком компаний; подписчики Finance
(`CheckPLCategoryDirectory`), Cash (`CheckCashflowCategoryDirectory`, кроме отключённых) и Balance
(`CheckBalanceArticleDirectory`, кроме архивных) сообщают соседние статьи с одинаковым названием
(`lower(btrim(name))`, один родитель) как `DirectoryDuplicate`; Finance ещё отмечает (`note()`,
на результат не влияет) деревья ОПиУ без единого кода шаблона. Находки — exit 1 и один
агрегированный `error` («Directory duplicates found», счётчики по справочникам).

| Кто | Что создаёт | Правило повторного запуска |
|---|---|---|
| Company (`CompanyOwnerMembershipCreator`, до события) | участник-владелец, проект «Общий» (`PROJECT_GENERAL`), ЦФО «Общий» (`CFO_GENERAL`) и их связь | — |
| Cash `EnsureCashflowSystemCategoriesOnCompanyCreated` | 7 системных статей ДДС | по `system_code` |
| Cash `ApplyCashflowCoreTemplateOnCompanyCreated` (priority −10, после системных) | ядро ДДС `config/cash/cashflow_templates/core.yaml` (v2): 7 групп и 30 статей с кодом консолидации (`group_code`), направлением и описанием «что входит и почему» с пометкой «ОПиУ — напрямую, в …» или «ОПиУ — не попадает»; связи с ОПиУ не ставит; одно на все профили; backfill не применяет | нет ни одной несистемной статьи ДДС |
| Cash `EnsureDefaultMoneyAccountsOnCompanyCreated` | «Основной счет» BANK RUB, касса «Основная» CASH RUB | нет ни одного денежного счёта |
| Finance `ApplyDefaultPLTreeOnCompanyCreated` | дерево ОПиУ шаблона профиля (`config/finance/pl_templates/`) | нет ни одной статьи ОПиУ |
| Balance `SeedBalanceStructureOnCompanyCreated` | книга (не инициализирована), статьи и учётные счета шаблона профиля (`config/balance/templates/`) | статьи — нет статей; счета — нет ни одного счёта |

Существующей компании ядро ДДС ставит `app:cash:cashflow-core:apply <companyId> [--execute]`
(`ReplaceUnusedCashflowTreeWithCoreAction`): без `--execute` печатает план; с `--execute`
команда владеет транзакцией (`wrapInTransaction`, `pg_advisory_xact_lock(hashtext(companyId))` —
тот же ключ, что у `CashflowCategoryStructureMigrator`). Внутри: системные статьи (идемпотентно),
открытые ИИ-подсказки на удаляемые статьи → `stale`, удаление несистемных статей (с листьев),
ядро. Если хоть на одну несистемную статью ссылается операция (в т. ч. удалённая), разбивка,
платёжный календарь или правило, а также пока подсказки ИИ ждут ответа (`requested`: ответ на
старый список статей сослался бы на удалённую), команда отказывает и данные не меняет. Открытые
подсказки берутся `FOR UPDATE`; если ядро создано не полностью (статью завели параллельно),
транзакция откатывается. Если дерево уже совпадает с ядром по путям названий, команда не
пересоздаёт его, а только проставляет `group_code` статьям без кода. Статья с кодом блокирует замену.

**Код консолидации `cashflow_categories.group_code`** (`varchar(64) NULL`, unique
`(company_id, group_code)`) — ключ, по которому статьи разных компаний сводятся в
консолидированный ДДС (задача `cashflow-group-chart`). Коды ядра заданы в `core.yaml`
(`{OP|FIN|INV}_{IN|OUT}[_SLUG]`, проверяет `CashflowCoreTemplateReader`, утверждены в
`docs/tasks/cashflow-group-chart/chart.md`) и не меняются. `CashflowCategory::assignGroupCode()`
назначает код один раз. Статью с кодом нельзя удалить (`assertCanDelete`, `PreRemove`) и
перенести (`setParent`); в форме правки поле «Родитель» скрыто (`lock_parent`), переименовать
можно. `DeleteCashflowCategoryAction` берёт блокировку дерева компании (`lockTree()`) и перепроверяет
код по строке под `FOR UPDATE` (`CashflowCategoryRepository::lockStoredPlacement()`,
`wrapInTransaction`): форма могла загрузить статью до того, как ей проставили код. `SaveCashflowCategoryAction` владеет транзакцией соединения
(`Connection::transactional()`, не `wrapInTransaction()` — тот сделал бы `flush()` изменённой формой
статьи и при отказе): `lockTreePlacements()` берёт `pg_advisory_xact_lock(hashtext(companyId))` (ключ
загрузки из JSON и синхронизации эталона) и читает родителя и код всех статей компании; по ним с
новым местом статьи перепроверяются: статья и родитель не удалены, цикл, глубина до 5 уровней с
потомками, уникальность кода, вид деятельности нового корня по базе равен вычисленному формой, а при
смене вида деятельности — состав поддерева по базе равен поддереву в памяти;
затем `lockStoredPlacement()` — код консолидации. Отказ — строкой из транзакции до записи, затем
`DomainException` (flash); EntityManager остаётся открытым. Команда берёт дерево компании
`lockTreeByCompany()` (FOR UPDATE + refresh) после advisory lock. Ставят код онбординг (`ApplyCashflowCoreTemplateAction`), `app:cash:cashflow-core:apply` и
синхронизация с эталоном группы.

**Синхронизация с эталоном группы** — `SyncCashflowGroupChartAction` и команда
`app:cash:group-chart:sync <companyId> [--execute]` (без `--execute` — план, `plan()` только
читает). Эталон участника группы (`ConsolidationGroupFacadeInterface::headOf() ≠ сама`) —
несистемные статьи головной компании; статьи головной без кода получают `group_code` = свой id.
Эталон головной компании и компании вне группы — `core.yaml`. Для каждого узла эталона, от
родителей к детям:
- статья с тем же кодом уже есть — ничего не меняется;
- одна статья без кода с тем же названием (регистр, «ё», знаки) в ветке привязанного родителя —
  получает код;
- две и больше, другое действующее направление (с наследованием от предков) или глубина больше
  5 уровней — конфликт: узел и его дети пропускаются;
- нет ни одной — статья создаётся. Обычная корневая статья головной создаётся корнем со своим
  `flowKind`; одноимённый корень участника с другим видом деятельности — конфликт.
Ничего не удаляется, не переименовывается и не переносится. Транзакцией владеет команда
(`wrapInTransaction`). Порядок блокировок: первой — блокировка кабинета владельца через
`ConsolidationGroupFacadeInterface::lockedHeadOf()` (та же, что у `ConfigureConsolidationGroupAction`;
состав читается из БД и не меняется до commit), затем `pg_advisory_xact_lock(hashtext(...))`
головной компании, потом компании (источник раньше производных; ключ тот же, что у
`CashflowCategoryStructureMigrator`), затем `lockTreeByCompany()` обеих. Применение с
изменениями пишется в журнал `cashflow_group_chart_applications` (миграция
`Version20261117180000`): `source` (`core`/`head`), `head_company_id`, счётчики привязанных,
созданных, конфликтов и кодов головной компании.

Экран «Эталон группы» — `GET /cashflow-categories/group-chart` (активная компания, ссылка со
страницы статей ДДС): эталон, план `plan()`, «Не сопоставлено» (несистемные статьи без кода,
`CashflowGroupChartSyncPlan::unmatched`) с выбором свободного кода эталона (`freeCodes`).
Данные — `GET /api/cash/cashflow-group-chart`. «Применить план» — `POST /api/cash/cashflow-group-chart/apply` (`ApplyCashflowGroupChartAction` владеет
транзакцией вокруг той же синхронизации). Ручная привязка — `POST /api/cash/cashflow-categories/{id}/group-code`:
`BindCashflowCategoryGroupCodeAction` владеет транзакцией, внутри `SyncCashflowGroupChartAction::bind()`
под теми же блокировками; только ставит код, дерево не перестраивает. Отказ (статья не своя или
системная, уже с кодом, кода нет в эталоне или он занят, другое действующее направление или вид
деятельности) — значением из транзакции до записи, затем `CashflowGroupChartBindingException` (422 `cashflow_group_code_refused`).
Привязка к статье головной без кода ставит коды головной, как синхронизация. Запись — FINANCE_WRITE.
Ночная проверка `app:directories:integrity-check`: `CheckCashflowGroupChartDrift` для компаний групп
(`headsOf`) делает `plan()` и при расхождении (привязать, создать, конфликты, статьи без кода)
пишет справочную строку `ДДС-группа` — на exit code не влияет; компании вне групп не проверяются.

**Загрузка дерева из JSON** — страница `/cashflow-categories/import`; `POST
/api/cash/cashflow-categories/import/preview` (файл до 1 МБ, ничего не пишет) и `POST …/import/apply`
(`payload`, `newIds`, `fingerprint` из предпросмотра); оба — FINANCE_WRITE. Формат файла —
выгрузка `GET /cashflow-categories/export/json`. План строит `CashflowCategoryImportPlanner`
(только читает): статья с `id` компании обновляется; без `id` или с UUID, которого нет ни у одной
компании, — создаётся (с этим `id`: он же ключ повтора); `id` статьи другой компании
(`CashflowCategoryRepository::findIdsOutsideCompany()`) или не UUID — отказ (принятый риск: по
известному UUID видно, есть ли он у другой компании; перебором uuid7 не найти); конфликт первичного
ключа при одновременном создании того же id в двух компаниях — отказ «Форма устарела», не 500;
родителя задаёт вложенность `children`, у статьи верхнего уровня — `parentId`; поля, которого нет
в файле, и статьи, которых нет в файле, загрузка не меняет и ничего не удаляет. Вид деятельности
читается только у корня, потомкам проставляется производным. Любая ошибка (системная статья,
перенос статьи с `group_code` или смена её `operationType`, глубина больше 5, цикл, дубль кода, чужая статья ОПиУ) отклоняет
файл целиком. `ImportCashflowCategoryTreeAction` владеет транзакцией (`wrapInTransaction`):
`pg_advisory_xact_lock(hashtext(companyId))` (ключ тот же, что у синхронизации эталона), затем
`lockTreeByCompany()`, пересчёт плана и сверка отпечатка с показанным в предпросмотре — при
расхождении отказ значением из транзакции до записи. Меняющиеся коды освобождаются промежуточным
`flush()` в той же транзакции. Ключ повтора — ID новых статей (UUIDv7), выданные предпросмотром и
возвращаемые формой: повторная отправка находит статьи созданными и ничего не пишет.

**Консолидированный ДДС группы** — `GET /finance/reports/cashflow/group?from=&to=` (по умолчанию —
текущий месяц) и `…/group/export.xlsx`, ссылка «ДДС группы» на странице отчёта ДДС. Группа активной
компании (`headOf`, `members` — головная первой). `BuildCashflowGroupReport` (только чтение): суммы
`CashflowGroupReportQuery` (один SQL по компаниям группы, охват как у `listCashflowReportRows`: строки
разбивки не удалённых транзакций, дата в периоде, знак по направлению) сворачиваются к ключу статьи —
ближайший предок с `group_code`; операция прямо на системной статье — `sys:<systemCode>` (секция);
статья без кода под системной и код, которого нет в дереве головной, — «Не сопоставлено». Строки —
дерево головной компании, суммы с подстатьями. Колонки компаний сохраняют полный оборот.
Колонка «Элиминация» сторнирует строки разбивки двух сверенных ног в периоде. Итого по группе
складывает колонки компаний и элиминацию со знаком. `CashIntragroupQuery` читает операции RUB
с ИНН контрагента другой компании группы в окне [from − 10; to + 10] дней. `IntragroupMatcher`
сопоставляет встречные ИНН, равные суммы и интервал от выплаты до поступления 0–5 дней,
жадно по разнице дней, дате выплаты, ID выплаты и поступления. `BuildCashflowReconciliation`
различает пары в периоде, деньги в пути и операции без пары. Одна нога в периоде сохраняет
свой оборот. Контроль: поступления минус выплаты равны нетто без пары плюс нетто в пути.
Последняя дата по активному RUB-счёту учитывает всю историю, отставание более трёх дней считается
от последней даты группы. Отчёт открывает один снимок REPEATABLE READ READ ONLY. Внешняя
транзакция вызывающего должна иметь изоляцию REPEATABLE READ или SERIALIZABLE. Другие валюты сохраняются отдельно по компаниям. Компании без ИНН
перечисляются предупреждением. Доступ (`CashflowGroupReportRequest`): владелец всех компаний
группы, иначе 403; компания вне группы — пояснение. DTO: `CashflowGroupReport`, `CashflowGroupReportLine`.

Страница и XLSX принимают `view=periods|companies`. По умолчанию открывается вид по периодам с шагом `month`. На странице заголовки и суммы статей ведут к виду по компаниям за даты колонки. Строки сверки ведут к спискам за те же даты.

Для вида по периодам `BuildCashflowGroupReport` принимает шаг week/month/quarter/year; без шага возвращает разрез по компаниям. В одном снимке `CashflowGroupReportQuery` агрегирует обороты по календарному периоду, компании, категории и валюте. `CashflowGroupPeriodProjection` распределяет уже сопоставленные ноги по колонкам. Внутри колонки элиминируется только полная пара. Итог всего диапазона учитывает обе ноги независимо от границ колонок. `CashFacade::getGroupReportOpeningBalances` выбирает RUB-счета всей группы, включая архивные. Общий с ДДС компании запрос регистра читает входящие остатки за одно обращение для всего списка счетов. Изменения баланса накапливаются в точных десятичных суммах. Основание недели для группы — понедельник, крайние колонки обрезаются по диапазону. При превышении 36 колонок шаг укрупняется вплоть до года. Диапазон свыше 36 календарных лет возвращает CashflowGroupRangeTooLarge сразу после проверки владельца, до чтения движений и счетов. В этом случае HTML и прямая ссылка экспорта возвращают HTTP 200 с формой выбора диапазона. В XLSX обоих видов точно представимые суммы записываются числами, остальные сохраняются точным десятичным текстом.

`CashIntragroupDecision` хранит в `cash_intragroup_decision` UUIDv7 формы, головную компанию,
тип `IntragroupDecisionType` (PAIR/UNPAIR), ID выплаты/поступления, автора и время. Три уникальности включают company_id головной компании:
по каждой ноге PAIR и по (company_id, type, outflow_transaction_id, inflow_transaction_id).
Действие решения ограничено текущей головой обеих компаний. При смене головы прежние записи
сохраняются, не попадают в сверку новой группы и снова учитываются при возврате конфигурации. При удалении операции решение сохраняется для разбора. Эффективные PAIR
резервируют обе ноги до автоматического подбора независимо от дат. UNPAIR запрещает только
одно сочетание. Если изменились направление, валюты, принадлежность, идентификация или равенство
сумм, недействительное решение не действует. Его можно удалить в сверке. Для ручной пары
даты могут идти в обратном порядке, суммы обязаны совпасть до копейки. Варианты ручного выбора
ограничены свободными встречными операциями ±15 дней с равной суммой.
`IntragroupDecisionAction` и `AssignIntragroupTaxIdAction` владеют транзакцией и commit.
Первая блокировка — кабинет через lockedHeadOf(), затем права владельца и строки компаний
в порядке ID, затем операции или карточка. Предложение ИНН проверяется при записи:
нормализованное название или префикс из 10/12 цифр другой компании. Двусмысленное совпадение
пропускается. Удаление решения адресуется UUID и головной компанией, повтор безопасен.

Экран сверки `GET …/group/reconciliation` использует тот же период и снимок. Ссылки раскрывают пары конкретной статьи, операцию в пути и дату встречной операции. Формы `POST …/reconciliation/decision`, `…/remove` и `…/inn` требуют FINANCE_WRITE, владения всей группой и CSRF для текущей головы. Action повторно проверяет голову под блокировкой, затем контроллер возвращает 303 на сверку за прежний период.

Компании, созданные до онбординга, дозаполняет `app:company:onboarding-backfill
[--company=<uuid>] [--execute --expected-count=N] [-v]` (`BackfillCompanyOnboardingAction`):
по каждой компании диспатчит `CompanyOnboardingBackfillEvent(companyId, businessProfile, execute)`; подписчики
Cash (`BackfillDefaultMoneyAccounts`), Finance (`BackfillDefaultPLTree`), Balance
(`BackfillBalanceSetup`: нет структуры — структура и счета, иначе только счета) теми же
правилами считают (dry-run, по умолчанию) или создают недостающее и пишут итог в
`report()`. `--execute` — только с `--expected-count`, равным числу компаний с пробелами из
dry-run; каждая компания — своя транзакция; останов на первой ошибке, повторный запуск
продолжает. ДДС не дозаполняется: системные статьи у существующих компаний уже есть.

### Удаление компании: запрос, срок ожидания, восстановление

Удаление двухшаговое (задача `docs/tasks/company-deletion`). Владелец запрашивает удаление на
`/company/{id}/delete` (`Company\Controller\Deletion\DeleteCompanyController`, GET — страница с
датой очистки, POST — ввод названия компании, сравнение без учёта регистра и лишних пробелов).
`RequestCompanyDeletionAction` в `wrapInTransaction` берёт `SELECT … FOR UPDATE` строки
`companies`, вызывает `Company::requestDeletion(now, userId)` (колонки `deletion_requested_at`,
`deletion_requested_by`), синхронно диспатчит `Company\Event\CompanyDeletionRequestedEvent(companyId)`
и коммитит; повтор — без изменений и без события. Не владелец — `CompanyDeletionNotAllowedException`
(404), неверное название — `CompanyDeletionConfirmationMismatchException` (ошибка формы, 422).
Данные хранятся `Company::DELETION_GRACE_DAYS` = 30 дней (`getDeletionDueAt()`); окончательная
очистка — этап 2 задачи.

Подписчики события только меняют сущности, коммитит Action:

| Кто | Что делает |
|---|---|
| Marketplace `DeactivateConnectionsOnCompanyDeletionRequested` | `marketplace_connections.is_active = false` (Seller и Performance) |
| MoySklad `DeactivateConnectionsOnCompanyDeletionRequested` | `moysklad_connections.is_active = false` |
| BankSync `DisableConnectionsOnCompanyDeletionRequested` | `ACTIVE`/`NEEDS_REAUTH` → `DISABLED`; согласие в банке не отзывается; OAuth callback, завершившийся после пометки, подключение не сохраняет (`BankCompanyDeletionRequestedException`, `FOR SHARE` строки компании) |
| Telegram `BlockBindingsOnCompanyDeletionRequested` | привязки клиентов → `blocked`, подписки на отчёты выключаются; новая привязка по ранее выданной ссылке отклоняется в `/start` (`FOR SHARE` строки компании) |

Помеченная компания: не попадает в список компаний (отдельный блок «Будут удалены» с кнопкой
«Восстановить»), переключатель, `company_set_active` (404), `ActiveCompanyService` (из сессии
игнорируется, выбирается другая компания владельца или участника), `getAllActiveCompanyIds()` /
`getAllActiveCompanyProfiles()` (обход компаний cron-командами) и напоминания биллинга; внешний API
(`AuthenticateApiKeyAction`) отвечает 403, ключ отчётов (`ReportApiKeyManager::findCompanyByRawKey`) не
находит компанию; `CompanyFacade::userHasAccess()` / `listAccessibleCompaniesForUser()` её не видят
(межкомпанийный импорт, права Баланса); напоминание биллинга из очереди не отправляется
(`SendBillingExpiryReminderHandler`) — доступ возвращается восстановлением.
Восстановление — `POST /company/{id}/restore` (`RestoreCompanyDeletionAction`, та же блокировка
строки): пометка снимается, подключения остаются выключенными — их включает пользователь. Оба
контроллера — в `ModuleAccessMap::EXEMPT_EXACT` (работают без активной компании) и в белом списке
`Billing\Domain\ReadOnlyRule`.

### `src/Company/Enum/CounterpartyDisplayNameSource.php`

```php
enum CounterpartyDisplayNameSource: string
{
    case AUTO = 'auto';      // правила CounterpartyDisplayNameFormatter
    case MANUAL = 'manual';  // правка пользователя, правила не трогают
}
```

## Модуль Deals

Условия и новые реализации принимают конкретный проект или системный «Общий». Если проект договора на дату признания стал группой, в акте нужна отдельная конкретная замена с проверкой допустимой пары. Предпросмотр и проведение используют один валидатор. Договор, его версии и даты не меняются. Ошибка нового выбора возвращается в projectId.

categoryTree дополняет категории доступными ветками. Активные пары ограничивают оба поля. В подтверждённой сделке неизменённые условия сохраняются.
- POST /api/deals/{id}/corrections требует Deals Write и Finance Write. Подписанный документ к действующему акту задаёт saleId, requestId, number, signedAt, reason, increase и lineAmounts по ID позиций с НДС. Изменение стоимости идёт в открытый период по исходным ставкам. Договор, объём исполнения и расходы сохраняются. Уменьшение гасит долг и создаёт обязательство по превышению. Увеличение сначала уменьшает непогашенные обязательства этого акта по датам, затем зачитывает свободные авансы сделки по датам назначения. Защищённые зачёты и исходный акт с корректировками не отменяются вручную.
- POST /api/deals/{id}/refunds требует тех же прав и requestId, reason, cashId, а также ровно одно основание paymentId или correctionId. Целая исходящая выплата покупателю в рублях без разбивки и ОПиУ возвращает свободный аванс со сторно НДС либо переплату без повторного изменения налога. История доступна в financials.corrections и refunds. Поступления за вычетом выплат, refund_due на конец периода, refund_vat и refunded за период. adjusted_realized учитывает корректировки.
- POST /api/deals/{id}/amendments требует Deals Write и Finance Write. Подписанная версия условий подтверждённой сделки хранится в deal_amendments. Под блокировкой сделки проверяются requestId, version, signedAt в открытом периоде и прежние остатки expectedRemaining. changes меняет сроки и реквизиты исполнения, remainingAmounts задаёт новую стоимость невыполненной части по позициям с НДС по исходной ставке. Суммы и НДС актов сохраняются. Изменять акт, закреплённый соглашением, можно только корректировкой. Цена единицы остаётся исходной. График, оплаты, авансы и проводки не меняются. financials отдаёт историю и условия на asOf. Для следующих актов и предпросмотра обязательна termsVersion последнего соглашения.
- POST /api/deals создаёт по requestId, принимает условия terms и возвращает id, number. POST /api/deals/{id}/edit (Deals Write) сохраняет header, terms с version и полный список charges с клиентскими UUID одной транзакцией EditDealAction под блокировкой сделки. Только для черновика. Ошибки строк привязаны к charges[uuid].поле.
- GET /api/deals поддерживает q по номеру, названию и контрагенту, sort date/amount/margin и dir asc/desc. В строке counterparty, type и itemCount. totals исключают отменённые, statusCounts игнорируют статус.
- ChargeKind (goods, material, service) доступен в фильтре kind, POST /api/deals/charge-types и PUT /api/deals/charge-types/{id}. Статью меняет только Finance Write. Форма передаёт при PUT исходную статью previousCategoryId (UUID или null), конфликт после блокировки даёт 409. При проведении DealCharge.expenseCategoryId приоритетнее общей статьи и выбора по типу. Выбор нужен только для строк без своей статьи.
- Статью по умолчанию задаёт форма типа расходов с проверкой прав записи Deals и Finance. При проведении ручных затрат expenseCategories передаёт явную статью по каждому типу. Допустима прежняя единая expenseCategoryId. Один документ содержит операцию на каждую статью за вычетом подтверждённого НДС.
- Распределение уже проведённых расходов. GET /api/deals/{id}/cost-sources возвращает остатки по рублёвым операциям текущей компании. POST /costs и /costs/unlink в карточке работают под правами записи Deals и Finance. При распределении блокируется основание. Пока действует связь, существенное изменение первичного документа запрещено. В прибыли сделки расход признаётся вместе с выручкой, дата исходной операции ОПиУ сохраняется. allocated_cost показывает все связанные суммы, source_cost — оборот по дате первички.
- В financials pending_vat показывает входной налог ручных затрат без решения о вычете. possible_duplicate отмечает совпадение типа, суммы и даты без автоматического исключения. missing_vat_terms показывает неполные налоговые условия. cost_variance и profit_variance — факт периода минус план договора.
- На общем режиме явно указанное освобождение по услуге (service, exempt) допустимо для реализации и аванса. Отсутствие ставки без режима освобождения не даёт такого права. Платёж со связью возврата и платёж сделки взаимоисключающие. Отвязка в закрытом периоде платежа запрещена.
- GET /api/deals/financials с groupBy=deal|customer|manager|project|center показывает валовую прибыль по подтверждённым сделкам с актом или корректировкой в периоде. Условия договора на asOf, bucket=UUID или none раскрывает группу до сделок и документов. Итоги и динамика по месяцам до пагинации. Рентабельность по суммам при положительной выручке. План прибыли при фактической выручке равен выручке без НДС за вычетом сметы признанного объёма. Корректировка без нового акта не добавляет плановых затрат. Неполная смета скрывает план и отклонение. Отчёт только читает данные. Подписи менеджеров из справочника доступны при правах записи в Deals и Finance.
- GET /api/deals/financials и /api/deals/{id}/financials требуют Deals Read и Finance Read. Обороты за from…asOf, остатки на конец asOf. История оснований в карточке за все даты. POST /terms меняет условия черновика с проверкой версии. POST /schedule создаёт поступление в календаре подтверждённой рублёвой сделки в той же транзакции. Статус и ожидаемая дата читаются из Cash, повтор ключа строки сохраняет связь.
- POST /api/deals/{id}/charges/deduction подтверждает вычет до проведения в открытом периоде. При наличии проведения сначала требуется отмена. Журнал Finance отмечает управляемые документы полем dealManaged.
- Отмена выручки относится к дате реализации, снятие долга — к более поздней из дат реализации и последнего зачёта, включая уже отменённые зачёты. Без категории ДДС подтверждение создания ОПиУ из платежа не разрешает создание документа.
- POST /api/deals/{id}/sales проводит подписанный первичный документ подтверждённой сделки через DealManager. Без разбивки признаётся весь договор. Частичные документы принимают quantities или lineAmounts по ID позиции, costItems для затрат конкретной позиции и costAmounts для ручного распределения. POST /api/deals/{id}/sales/preview возвращает расчёт и версию для сверки при проведении. Доли считаются от оставшейся выручки без НДС. Снимки в deal_sales.breakdown неизменны, NULL означает полное признание. Нужны Deals Write, Finance Write, подключение Deals, открытый период, профиль на дату налога, покупатель и книга расчётов. FinanceFacade::postDealSale записывает DEAL_SALE с источником DEALS на сумму без НДС. Подтверждённые прямые расходы идут отдельным документом через postDealCost, до подтверждения вычета расход включает весь входной НДС.
- `DealsFacade::cashLinks(companyId, cashIds)` — ID действующих оплат и возвратов сделок по каждой операции ДДС; один запрос на пакет, только чтение.
- SettlementFacade::postDealReceivable принимает полную сумму с НДС. DealsFacade::activeSaleGross подтверждает активную связь для конкретной компании, покупателя и документа. Источник DEALS защищён от ручной правки. Отмена через POST /api/deals/{id}/sales/cancel обращает зачёты и обязательство до отмены документов.
- paid_at — дата ДДС, assigned_at — дата назначения в регистре. До назначения повторно распределённая оплата показывается нераспределённой. Акт после назначения закрывается датой признания с зачётом НДС аванса. Освобождение ранее зачтённого аванса проводится не раньше последнего движения.
- POST /api/deals/{id}/payments с saleAmounts по ID актов и advances по ID сделок принимает явное назначение части поступления одного покупателя. Свободный остаток остаётся на общей позиции Settlement. Повтор с тем же requestId проверяет состав. Дополнить можно только свободный остаток. У каждой доли в deal_payments свой НДС аванса. reassigned исключает переназначенные суммы из предыдущего назначения, сохраняя исходный gross. В choices доступны receipts.available и paymentTargets. Для снятия распределения целиком /payments/detach требует distributionVersion из payments[].distribution_version. Проверяются все периоды. ДДС и признание выручки не меняются.
- Старый запрос без обоих полей продолжает привязывать целое рублёвое поступление. Оплата погашает остатки по дате признания. Аванс может закрыть несколько актов. При отмене одного акта остальные зачёты сохраняются. Ранее полученный аванс восстанавливается. Освободившаяся оплата долга отражается в unallocated и исключается из автоматических зачётов и расчёта аванса. Свободный аванс при отвязке сохраняется. DealsFacade::assertCashAvailable и assertFreeItem защищают привязанные платежи от повторной выручки и чужих зачётов независимо от подключения модуля. Платежи вне сделок работают по правилам Cash.

- Для позиции черновика доступны vatMode (included, extra, exempt), vatRate и plannedCost (затраты на всю строку в рублях). amount включает НДС, netAmount и vatAmount возвращаются отдельно. Без выбора налоговых условий старые позиции сохраняют прежние суммы. Это плановая оценка, проведение при добавлении позиции отсутствует.

- Реестр `/deals` — shell React-острова `deals-list` (`assets/react/modules/deals`): страница отдаёт право записи и подписи статусов и каналов, список остров берёт из API. Создание и правка — React-остров `deal-form` на `/deals/new` и `/deals/{id}/edit` (Deals Write).
- `GET /api/deals` (Deals Read) — `dateFrom`/`dateTo` по дате признания включительно, `status`, `channel`, `page`, `limit` (до 200). Страница за концом списка — пустая с прежним `total`. Неверный параметр — 422 `validation_failed` с `fields` (`DealsExceptionListener`).
- Справочник `/deals/charge-types` — shell острова `charge-types`; создание и правка типа — остров `charge-type-form`. Подстановка статьи при создании по коду COGS_PRODUCT_REV (резерв COGS) или COGS_MATERIALS (резерв MATERIALS), только из доступных расходов. `GET /api/deals/charge-types` (Deals Read) — `isActive` (`1`/`0`), `q` по коду и названию, `kind`, `page`, `limit`. Счётчики counts без фильтра активности. `POST …/{id}/active` `{active}` (Deals Write) записывает нужное состояние, повтор безопасен.
- Сделку меняет только `DealManager`, он же коммитит. Изменение берёт строку сделки `FOR UPDATE` до проверки статуса и пересчёта итогов. Сумма позиции — количество × цена, до копейки по обычным правилам (0,115 → 0,12); номер строки назначается под той же блокировкой.
- Карточка `/deals/{id}` — shell острова `deal-card` (вкладка — `?tab=`). `GET /api/deals/{id}` (Deals Read) отдаёт сделку целиком: `DealCardResponse` с контрагентом, позициями, расходами и корректировками; любое изменение (Deals Write) возвращает её же. `PUT …/{id}` — шапка без номера, `POST …/confirm`, `…/cancel`, `POST …/items`, `PUT`/`DELETE …/items/{itemId}`, `POST …/charges`, `DELETE …/charges/{chargeId}`, `POST …/adjustments`.
- Шапка, позиции, расходы и старые корректировки доступны для прямого изменения только в черновике. Возврат и скидка принимаются без знака и уменьшают сумму сделки, исправление — со знаком: минус уменьшает. Отказ по статусу — 409 `invalid_state`, чужая сделка — 404, неверные данные — 422 `validation_failed`. Числа — строки с точкой, до двух знаков: количество до 7 цифр, цена до 8, сумма до 12; итог сделки больше `numeric(18,2)` — тоже 422.
- Создание сделки, позиции, расхода и корректировки несёт `requestId` — он же ID создаваемой записи. Повтор возвращает уже созданное, та же форма с другими данными — 422. В API ключ обязателен.
- Изменяющие запросы `/api/deals/*` (маршруты `api_deal_*`) — `X-CSRF-Token`, id `deals_api` (`DealsApiCsrfListener`), иначе 403 `invalid_csrf`.

## Модуль Payroll

Новый сотрудник без предвыбранного проекта. Для shares и bonuses прежняя группа допустима только в том же поле профиля либо строки того же сотрудника и месяца. При переносе группа даёт 422 с ключом employeeId.field.projectId.

В choices сохранены карты допустимых id. categoryTree и projectTree добавляют иерархию для формы. Расходные строки ввода и пары проверяет PayrollAction.

Кабинет `GET /payroll?month=YYYY-MM`, справочник `tab=employees`, историческая версия `revision=N`. Изменения через `POST /payroll/change` с X-CSRF-Token, связанным с активной компанией. Персональные данные доступны при одновременных finance.write и admin.write. Журнал Finance возвращает `DocumentJournalRow.payrollManaged` для управления доступными действиями.

Перед проведением FinanceFacade::salaryCashDocuments возвращает действующие зарплатные документы из ДДС за всю историю. При их наличии нужна сверка и явное подтверждение актуального списка. Изменения старых документов не выполняются.

Управленческие начисления в RUB. Справочник `payroll_employee` хранит настройки и версию карточки, архив сохраняет историю. `payroll_revision` хранит снимки состава, сумм и операций с автором и временем UTC. Актуальна последняя версия компании и месяца. Ненулевой document_id означает проведение. В снимках используется JSON, порядок долей определяет распределение копеек.

`PayrollAction::change` сериализует записи через блокировку компании, сверяет версию и границу закрытия, при проведении берёт только сохранённый черновик. Фикс и премия делятся по накопленным процентам либо премия задаётся суммами. Обязателен проект, включая «Общий». ЦФО опционален и проверяется для каждого проекта. Статья расходная LEAF_INPUT. Налоги, выплаты и кадровый учёт в расчёт не входят.

`FinanceFacade::postPayroll` и `cancelPayroll` участвуют в транзакции PayrollAction вместе с регистром. Документ на последний день месяца имеет тип PAYROLL и источник payroll. Ручные документы этого типа остаются самостоятельными. Операции сгруппированы по статье, проекту, ЦФО и компоненту, без ФИО. Отмена мягко удаляет документ и открывает новую версию черновика.

`CashFacade::salaryAllowsPlDocument` проверяет разрешение формирования ОПиУ из стандартной ветки OP_OUT_SALARY до проведения. `PayrollFacadeInterface::hasPostedSheet(companyId)` защищает оба пути создания ОПиУ из выплат в этой ветке, восстановление и сохранение активного документа (включая транзакции с несколькими строками), пока есть проведённая ведомость. При ручном изменении категории или разбивки переход в зарплатную ветку с активным документом также запрещён. Свои статьи выплат компания настраивает отдельно, сопоставления по названиям или суммам нет.

## Модуль Finance

PLCategoryFacade::inputTree(string $companyId, ?PLFlow $flow = null) выдаёт видимые LEAF_INPUT и их предков с parentId и selectable. Предки сами по себе не дают права на назначение.

DocumentCard.options.categories отдаёт selectable по LEAF_INPUT. При изменении категории операции документа DocumentOperationType разрешает только строку ввода либо снятие назначения. Исходная ссылка той же операции допустима.

### Аудит статей ОПиУ

usage — активные операции, связи и наличие планов за период, доля по модулю факта среди расходных листьев одного родителя. Режимы advice и advice-status (FINANCE_WRITE) — отдельная задача pl_advice по названию, запросу и максимум 150 строкам. На действующей статье код и направление из ответа не принимаются. Предложения не записывают финансовых данных.

Режим impact (FINANCE_WRITE) сравнивает одну несохранённую карточку с деревом активной компании на снимке регистра за 1–12 календарных месяцев по компании в целом. Идентификаторы статей сохраняются. При смене движения PLRegisterUpdater классифицирует копии операций статьи без записи. Для ставки по месяцам и FX в withFacts передаётся followPeriod=true. При неполных данных или запрещённой правке возвращается 422.


Внутренний POST `/pl-categories/assistant/{mode}` использует CSRF журнала и FINANCE_READ. Режимы audit, explain и formula (последний с FINANCE_WRITE) проверяют граф и черновик без сохранения. Контрольный вклад — разность расчётов 1 и 0 на дереве активной компании (`PlReportCalculator::withTree`), без фактических сумм. duplicates запускает по кнопке задачу `pl_duplicates` через ServiceGateway, status запрашивает результат. До 150 путей и типов, до 12 предположений. Ключ Redis учитывает компанию, пользователя, тип, вход и версию дерева, TTL 30 минут. Запись в справочник отсутствует.

- Подписанная корректировка по сделке использует DEAL_SALE с источником deals. Отрицательная строка вычитается из дохода по исходной статье в регистре, журналах и JSON-выгрузке. ДДС при возврате не создаёт вторую операцию.
- DealExpenseFacade отбирает строки действующих обычных расходов, исключает системные начисления и возвраты, повторно проверяет строку под блокировкой FinanceSettlementSourceQuery.

`CustomerInvoiceFacade::applySnapshot()` хранит внешний реестр счетов покупателей отдельно от документов ОПиУ. Ключ — компания, источник, подключение, организация и GUID. Содержимое и упорядоченные позиции сохраняются в JSONB. Полные снимки по периоду в `customer_invoice_snapshot` защищают от запоздавших вставок даже после пустой выборки.

### Finance: Ingestion P&L projection is disabled

- Ingestion canonical transactions are not projected into `PLDailyTotal`, `PLMonthlySnapshot`, `Document`, or `DocumentOperation`.
- The dirty-period table, rebuild actions, batch command, and `PnlFacade` integration have been removed. Finance/Marketplace legacy writers remain responsible for P&L aggregates.
- Запрет закреплён машинно: правило PHPat `ModuleBoundaryRules::test_ingestion_does_not_create_pnl_operations()` запрещает любую зависимость `App\Ingestion` от `App\Finance`. Один запрет на весь namespace закрывает и прямой путь, и обращение через фасад. Исполняется в составе `make site-stan`.
- Надгробия удалены: `MarkPnlPeriodDirtyMessage`, `RebuildPnlPeriodMessage`, их обработчики и транспорт `pnl_rebuild` больше не существуют. Очередь была пуста на PROD; ни один воркер транспорт не слушал.
- Из `IngestionFacade` убран `getTransactions()` — он добавлялся для отменённого этапа ОПиУ и вызывающих не имел; вместе с ним удалён `FinancialTransactionView`. `countOpenIssues()` оставлен: спецификация определяет его как admin-контракт, к ОПиУ он отношения не имеет.

### Finance: перенос дерева категорий ОПиУ между компаниями

- `ImportPLCategoryTreeAction` принимает источник как `list<App\Finance\Application\DTO\PLCategoryTreeNode>` в DFS pre-order, а не компанию: одно и то же дерево приходит либо из другой компании аккаунта, либо из файла, выгруженного в чужом аккаунте. Матчинг узла — по `code`, при его отсутствии по `(parent, name)`; узлы целевой компании, отсутствующие в источнике, не удаляются и не изменяются. Второго дерева импорт не строит (все режимы): если у компании есть статьи и импорт создаёт корневую статью, источник должен опознать своими корневыми узлами (по коду или `(parent, name)`) не меньше половины корневых статей компании и хотя бы одну — корень компании, совпавший со вложенным узлом, остаётся корнем и опознанным не считается — иначе `Finance\Exception\PLTreeWouldDuplicateException` (наследник `\DomainException`: экран показывает отказ, команда — exit 1). В режиме шаблона (`onlyCreate`) новая статья, похожая по названию на неопознанную статью компании (`Finance\Application\Service\PLCategoryNameSimilarity`: одинаковые после нормализации регистра, «ё», знаков и пробелов либо одно совпадает с началом другого до разделителя `/ ( , : ; |` или тире с пробелами, не короче 6 символов; продолжение словами — другая статья) не создаётся вместе со своими новыми потомками; одна статья компании гасит не больше одного узла, точные совпадения — в приоритете. Результат — `ImportPLCategoryTreeResult::$similar` и `$skippedWithSimilar` (потомки), там же `companyRoots` и `recognizedRoots`. Правило «потомков суммирует только подытог без формулы» — `PLCategoryType::sumsChildren()`.
- «Сопоставить с шаблоном» (`/pl-categories/import/template-mapping`, данные и запись — `GET|POST /api/finance/pl-categories/import/template-mapping`): статьи шаблона профиля компании, которых у неё нет по коду (`PLTemplateMappingBuilder`), с выбором своей статьи без кода того же типа и подсказкой по похожему названию. `BindPLCategoriesToTemplateAction(companyId, [code => categoryId])` присваивает коды одной транзакцией; сопоставляется статья того же типа и уровня (корень — с корнем шаблона), группе шаблона, суммирующей потомков, — только суммирующая статья; любое нарушение (код не из шаблона или занят, статья чужая, с кодом, другого типа или уровня, выбрана дважды) — `PLTemplateBindingException`, ничего не записано. Статьи перечитываются под блокировкой строки (в порядке id) внутри транзакции и проверяются заново целиком: одновременное сохранение или правка статьи не проходят мимо проверок. После сопоставления «Базовый шаблон ОПиУ» дополняет дерево компании вместо второго дерева.
- `PLCategoryTreeExporter` — единственное место сериализации формата обмена (`fromEntities()`, `toFilePayload()`), `PLCategoryTreeFileReader::read()` — единственное место разбора и валидации файла. Набор полей в обоих обязан совпадать с `ImportPLCategoryTreeAction::applyFields()`; расхождение означает тихую потерю настройки строки P&L при переносе. Код статьи в форме и в файле — `Formula\Tokenizer::IDENT_PATTERN` (латиница, цифры, `_`, не с цифры): другой код формула не прочтёт одним именем; до 64 символов, имена `PlFormulaVariables::NAMES` запрещены.
- Формат файла v1 (`PLCategoryTreeExporter::FORMAT_VERSION`): `{version, exportedAt, company, categories[]}`, категория — `{name, code, type, format, flow, expenseType, weightInParent, isVisible, formula, calcOrder, sortOrder, children[]}`. `id` и `level` не пишутся и не читаются: идентификаторы чужого аккаунта в целевой компании смысла не имеют, уровень выводится из вложенности. Читатель игнорирует неизвестные ключи и дополнительно принимает голый массив категорий — формат прежней выгрузки без конверта. Категория обязана нести весь набор полей: импорт перезаписывает поля целиком, поэтому отсутствующее поле означало бы тихую замену настройки строки P&L значением по умолчанию (`flow` INCOME → NONE, вес −0.5000 → 1.0000) под видом обычного «обновить». `children` необязателен.
- Импорт всегда идёт в активную компанию; из файла не читается ни идентификатор компании, ни идентификаторы категорий. Ограничения читателя: 1 МБ, 1000 узлов, 5 уровней, уникальность `code` внутри файла (иначе нарушается `uniq_plcat_company_code` уже в середине транзакции).
- Удаление статьи ОПиУ (`DeletePLCategoryAction`): `pl_daily_totals` статьи переносятся в «Без категории»; удаление отклоняется (`Finance\Exception\PLCategoryInUseException`), если `Finance\Infrastructure\Query\PLCategoryUsageQuery` находит вложенные статьи, операции документов (в т. ч. удалённых), статьи ДДС, кредиты (проценты/комиссия) или правила разнесения продаж маркетплейсов; FK-отказ в гонке — то же исключение. Причина видна заранее: в списке — окно острова `pl-categories`, в карточке — то же окно (`DeleteCategoryDialog`) со ссылкой-выходом на каждую причину (`exitLinks`): документы и удалённые документы со статьёй (`/documents/deleted?category=`), связанные статьи ДДС и кредиты поимённо (`PLCategoryUsage::$cashflowCategoryRefs`, `$loanRefs`; больше трёх — список), правила продаж маркетплейсов, из карточки — список статей.
- Экран «Категории ОПиУ» (`/pl-categories/`) — React-остров `pl-categories` на session-API: `GET /api/finance/pl-categories` (`PLCategoryListQuery`, `FINANCE_READ`) — всё дерево активной компании в порядке обхода без постраничной разбивки: поиск и раскрытие работают на клиенте; строка несёт использование (без операций удалённых документов), причину запрета удаления со ссылками (`PLCategoryExitLinks`, в отключённый или недоступный модуль ссылки нет) и `unknownCodes` — коды формулы, которых нет у компании (`PLCategoryFormulas`: регистр и имена функций — как в отчёте). Формула отдаётся только у итогов и показателей: у статьи ввода отчёт её не считает. `POST …/{id}/move` `{direction: up|down}` и `DELETE …/{id}` — `FINANCE_WRITE`, CSRF и формат ошибок общие с журналом документов (`DocumentJournalApiSubscriber`).
- Все страницы раздела (`/pl-categories/`, `/new`, `/{id}/edit`, `/import`, `/import/template-mapping`) — оболочка `templates/pl_category/page.html.twig` с тем же островом, страница — `data-page`; запись только через `/api/finance/pl-categories*` (`FINANCE_WRITE`, CSRF `finance_documents_api`). Форма: `GET …/form?parent=`, `GET|PUT …/{id}`, `POST …` — `PLCategoryFormRequest`, правила полей в `PLCategoryFormType`. Создание (`CreatePLCategoryAction`) идемпотентно: `id` из тела — ключ повтора, тот же запрос возвращает ту же статью, другие данные с тем же ключом — `PLCategoryAlreadySavedException` (409 `pl_category_already_saved`); место среди соседей назначает сервер. Импорт: `GET …/import` (источники, происхождение дерева), `GET …/import/preview?source=company|template` (`FINANCE_READ`), `POST …/import/preview` (файл), `POST …/import/apply`, `GET|POST …/import/marketplace`. Файл между предпросмотром и применением хранит страница: `payload` при применении разбирается и проверяется заново. Проверка формулы, влияние на ОПиУ и помощник ИИ — `/pl-categories/assistant/*` (`PLAssistantController`).
- Порядок статей (`MovePLCategoryAction`): обмен `sortOrder` с соседом того же родителя одной транзакцией под `FOR UPDATE` соседей; при повторах или неровном шаге соседи сначала перенумеровываются с шагом 10. Крайняя статья — `PLCategoryMoveException` (422).
- Режимы импорта из файла и из компании: по умолчанию «только добавить» (`ImportPLCategoryTreeCommand::$updateExisting = false`) — совпавшие статьи не меняются и служат родителями новым; перезапись совпавших — только по отметке «Также обновить существующие статьи» в предпросмотре. Предпросмотр считает оба режима; у обновляемой строки `ImportPLCategoryTreeRow::$changes` — список `ImportPLCategoryTreeFieldChange` (поле, было, станет, `affectsReport` — родитель, код, тип, движение, вес, формула, порядок расчёта). Применение передаёт `expectedFingerprint` выбранного режима (`ImportPLCategoryTreeResult::$fingerprint` — хеш всего, что импорт запишет: поля источника, место в дереве и текущие значения обновляемых полей); другой план к моменту применения — `Finance\Exception\PLImportPreviewOutdatedException` (наследник `\DomainException`), ничего не меняется. Шаблон и статьи маркетплейса — режим `onlyCreate`, без отпечатка.
- Переменные формул — `Finance\Report\PlFormulaVariables`: `VAT_RATE` (ставка НДС по `VatMode::ratePercentOn()`) и `TAX_RATE` (`CompanyTaxProfileDTO::$taxRatePercent`), обе в процентах, из налогового профиля на последний день периода отчёта (`PlReportPeriod::$to`; профиль меняется с 1-го числа, для месяца точно). Если ставки в месяцах периода различаются (квартал, год, «Итого» через смену профиля), денежные статьи (`PLValueFormat::MONEY`), чья формула читает переменную напрямую или через неденежные статьи (`TAX_PCT = TAX_RATE`), считаются помесячно и складываются — итог равен сумме месячных колонок, зависящие от них статьи берут сложенное значение; проценты и коэффициенты остаются по ставке конца периода (`PlReportCalculator::sumByMonthsIfRateChanges()`). Расчёт на заранее посчитанных фактах (`withFacts()`: предпросмотр ОПиУ по тегам и проектам, бюджет) по месяцам не раскладывается — сумма колонки от периода не зависит; там переменная берётся по ставке конца переданного периода. Пример: `REV_TOTAL * TAX_RATE / 100`. Профиль читается, только если переменная есть в формуле; незаданная ставка (нет профиля, пустая ставка налога, калькулятор собран без `PlFormulaVariables`) — 0 и предупреждение в `PlReportResult::$warnings`. Имена зарезервированы: переменная выигрывает у статьи с тем же кодом, форма статьи такой код отклоняет, импорт дерева не считает их неизвестными кодами; в форме статьи — вкладка «Системные» палитры переменных.
- `FX_DIFFERENCE` — третья переменная формул (`PlFormulaVariables::fxDifferences()`): курсовая разница периода, ₽, — сумма строки «Курсовая разница» отчёта ДДС в рублях (`CashflowReportBuilder`, `rub.fxDifference`) за те же даты, своей формулы у ОПиУ нет. Отчёт ДДС строится один на весь диапазон (`PlReportGridBuilder`; по дням — для группировок «день» и «неделя»), поэтому колонки совпадают с колонками ДДС за тот же диапазон; валютная операция без статьи, как и в ДДС, в расчётное сальдо не входит — отдельный отчёт за один из месяцев может от колонки отличаться. Считается, только если переменная есть в формуле, и только по компании в целом: под фильтром и в разрезе проектов/ЦФО и на заранее посчитанных фактах (`withFacts()`: предпросмотр, бюджет) — 0 и предупреждение; нет курса ЦБ хотя бы на одну дату диапазона — тоже 0 и предупреждение с валютой и датой (есть и в XLSX); нет иностранной валюты — 0. Место строки и участие в чистой прибыли задаёт дерево компании (статья KPI `FX_DIFF` = `FX_DIFFERENCE`); в шаблоны дерева не входит.
- Формулы переносятся как есть. `ImportPLCategoryTreeResult::$unresolvedFormulaCodes` — предупреждение о токенах формул, которых не будет в целевой компании после импорта; это эвристика на токенах — `PLFormulaCodeChecker`, общая со списком статей.
- Базовый шаблон дерева — по профилю бизнеса компании: реестр `finance.pl_templates` (`config/services.yaml`), файлы `config/finance/pl_templates/<profile>.json` (формат v1 + `profile`, `templateVersion`; `DefaultPLCategoryTreeProvider::nodes(BusinessProfile)`): коды статей совпадают с `pl_code` шаблонов маппинга маркетплейсов, согласие держит `DefaultPLCategoryTreeProviderTest`. Применяется экраном импорта («Базовый шаблон ОПиУ») или `app:finance:pl-tree:apply-default <companyId> [--execute]` (печатает `create`/`similar`/`skip` и итог `create N, keep existing M, similar S; company roots recognized K of R`) в режиме `ImportPLCategoryTreeCommand::$onlyCreate`: совпавшие по коду категории не меняются и служат родителями новым; если в шаблоне статья — подытог без формулы (сумма потомков), а у компании совпавшая по коду статья так не считается (строка ввода, KPI, подытог с формулой — `PlReportCalculator` потомков не суммирует), импорт отказывает: новые статьи под ней выпали бы из итогов.
- Происхождение дерева — `Finance\Entity\PLTemplateApplication` (`pl_template_applications`): каждое применение стартового шаблона, создавшее статьи (профиль, `templateVersion`, сколько создано, источник `onboarding|screen|command`). Единый путь — `ApplyDefaultPLTemplateAction(companyId, dryRun, source, ?profile)`: импорт в режиме `onlyCreate` и запись одной транзакцией; экран, команда и `EnsureDefaultPLTreeAction` вызывают его. Происхождение — последняя запись (`PLTemplateApplicationRepository::findLatestByCompanyId()`); шаблон другого профиля к непустому дереву с происхождением не применяется (`PLTemplateProfileMismatchException`), проверка повторяется под `pg_advisory_xact_lock` по компании; пустое дерево собирается любым шаблоном. У компаний без записи (созданы до учёта) проверки нет. Экран импорта показывает происхождение.
- Статьи маркетплейса в «Базовом» дереве — `ExtendPLTreeWithMarketplaceAction(companyId, dryRun)`: шаблон `config/finance/pl_templates/universal_marketplace_extension.json` (параметр `finance.pl_marketplace_extension`, `DefaultPLCategoryTreeProvider::marketplaceExtension()`) — полное дерево «Базового» со вставленными статьями маркетплейсного шаблона (те же коды и места; все коды шаблонов маппинга затрат и продаж — `TemplateRegistryTest`) и формулами `REV_TOTAL = REV_SALES_TOTAL + REV_NOT_SPP_TOTAL`, `EBITDA = GROSS_PROFIT + PROMO_TOTAL + OPEX_WH_TOTAL + PRODUCT_INFRA_TOTAL + OVERHEAD_TOTAL` («Выручка с СПП» — справочно, вне итогов). Только компания `UNIVERSAL` с деревом «Базового» (`GROSS_PROFIT`, `REV_SALES_TOTAL`); статьи — импортом `onlyCreate`, формула заменяется, только если она всё ещё шаблонная (иначе `PLTreeExtensionException`), под той же блокировкой по компании и условной записью; уже существующие статьи маркетплейса и итоги должны стоять на местах шаблона и быть его типа, статьи ввода шаблона — с его направлением; похожая своя статья отклоняет дополнение; итоги на пути к `NET_PROFIT` должны считаться по шаблону (шаблонные формулы KPI, группы без формул). Перед фиксацией — сверка расчётом (`PLContributionVerifier`: тот же `PlReportCalculator`, по прогону на статью): вклад каждой статьи ввода шаблона в `REV_TOTAL`, `GROSS_PROFIT`, `EBITDA` и `NET_PROFIT` — как по самому шаблону (там итоги — суммы), иначе откат; запись происхождения `UNIVERSAL` / `mp_extension`. Экран импорта — карточка «Статьи маркетплейса» (`?source=marketplace`, применение — `PLMarketplaceExtensionController`, `FINANCE_WRITE`). `FinanceFacade::needsMarketplacePlExtension(companyId)` — подсказка на `/marketplace/connections` у компании «Базовый» с подключением.
- Новая компания получает базовый шаблон автоматически: `Finance\EventListener\ApplyDefaultPLTreeOnCompanyCreated` на `CompanyCreatedEvent` вызывает `EnsureDefaultPLTreeAction(companyId, profile: из события)` — шаблон профиля применяется тем же импортом в режиме `onlyCreate`, только если у компании нет ни одной статьи ОПиУ (`PLCategoryRepository::existsByCompanyId()`); настроенное дерево не дополняется. Ошибка шаблона или импорта откатывает создание компании. Импорт в компанию без статей не ищет совпадения по каждому узлу — искать нечего.

### Finance: страница отчёта ОПиУ

- `/finance/report/preview` (`PlReportPreviewController::preview`, `FINANCE_READ`) — Twig размещает остров `pl-report` в единой области
  прокрутки, панель `ReportToolbar` и таблица `ReportTable` общие с ДДС, Vite entry `pl_report_page`. Закрепляется существующая
  корневая строка `NET_PROFIT`, при достаточной ширине также колонка `_total`. Раскрытие сохраняется по компании. Props: `companyId`, `filters` (адрес, разобранный
  сервером), `projects`, `centers`, `presets`, `taxProfile`, `routes` (`api`, `xlsx`, `json`, `journal`).
- `GET /api/finance/pl-report` (`Controller\Api\PlReport\GetPlReportController`, `FINANCE_READ`) — те же параметры, что в
  адресе страницы, плюс `company`: не активная компания → 409 `company_changed`, остров открывает
  страницу заново без отбора по проектам и ЦФО. Ответ —
  `filters`, `projects`, `centers` (справочники панели), `columns` (периоды либо проекты и `_total`), `rows` (дерево в порядке обхода, значения — строки
  `ValueFormatter`), `warnings`. Расчёт, округление и знаки — только на сервере.
- Переход из ячейки в журнал «Документы ОПиУ → Операции» (`Report\PlReportDrilldown`): `rows[].drill` — значение строки
  есть сумма операций (статья ввода с кодом без вложенных либо группа без формулы, где всё дерево — такие строки с весом 1;
  KPI, формулы, веса ≠ 1 и неденежные — без перехода); `columns[].journal` — фильтры журнала колонки (`dateFrom`,
  `dateTo`, `status=ACTIVE`, один `projectDirection` без вложенных, один `responsibilityCenter`) или `null`;
  `columns[].journal_skip` — строки без перехода в этой колонке: в её отборе есть операции, которые журнал покажет, а
  отчёт не считает (`DocumentOperationRepository::findOutsidePlReport()`: без проекта ни в строке, ни в шапке — регистр
  их пропускает; на статье не типа «ввод»), их статья и её предки; `journal_hint` — почему части ссылок нет (несколько
  проектов или ЦФО, проект с вложенными, такие операции). Остров добавляет `category` и `includeChildren=1`, ссылки у
  нулевых сумм нет. Инвариант: «Результат» журнала по ссылке равен ячейке (`PlReportDrilldownTest`).
- Параметры разбирает `Infrastructure\Http\PlReportPreviewParamsResolver`, отчёт строит `Report\PlReportPreviewBuilder` —
  одни и те же у API, `/json` и `/xlsx`, поэтому выгрузка совпадает с экраном. Отбор `null` — без ограничения (входят
  суммы без ЦФО), пустой список при маркере `projectFiltersPresent` / `responsibilityCenterFiltersPresent` — ничего не
  выбрано; `projectFiltersPresent=all` — все проекты без перечня id: ссылка включает и созданные позже, «Итого» по проектам
  — по их объединению, как у списков; остров пишет его вместо полного списка, а для всех ЦФО не пишет ничего. Старые
  одиночные `projectDirectionId` и `responsibilityCenterId` действуют.

### Finance: уровень строки отчёта ОПиУ

- Факт строки ввода (`LEAF_INPUT`) `PlReportCalculator` берёт из `FactsProviderInterface::value()`, которому передаётся сама статья (`PLCategory`): `PLDailyTotalFactsProvider` суммирует `pl_daily_totals` по ID статьи, код для отчёта не обязателен. Код статьи нужен формулам и `InMemoryFactsProvider` (предпросмотр по тегам и проектам, бюджет — факты, заранее собранные по кодам).
- `PlComputedRow::$level` — глубина строки в обходе дерева `PlReportCalculator` (корень = 1), а не сохранённый `PLCategory.level`. Это значение уходит в веб-отчёт, его сворачивание, XLSX, JSON предпросмотра и публичный JSON. Строка считается группой, если следующая строка глубже, поэтому устаревший `level` в БД не должен превращать лист в группу.
- `PLCategory.level` — денормализованная глубина: `setParent()` пересчитывает её каскадом по потомкам. Предел 5 уровней проверяют вызывающие (форма «Создать»/«Изменить» предлагает только подходящих родителей, импорт проверяет итоговое дерево).

### Finance: выгрузка операций ОПиУ в JSON

- `App\Finance\Infrastructure\Export\PlOperationJsonExporter::export(companyId, companyName, exportedAt)` — единственное место сборки плоской выгрузки операций ОПиУ. Строка результата = одна `DocumentOperation` с продублированными полями своего документа; конверт `{exported_at, company, count, operations[]}`.
- Маршрут `document_operations_export_json` (`GET /documents/operations/export.json`, `PlOperationJsonExportController`) — кнопка «Выгрузить JSON» в шапке страницы «Документы ОПиУ». Путь намеренно из двух сегментов: `/documents/export.json` перехватил бы `document_show` (`/documents/{id}`).
- Выгрузка отдаёт все операции активной компании: фильтры страницы `document_index` (поиск, период, направление, проект, ЦФО и др.) к ней не применяются — кнопка выгружает всё. Изоляция компании — `WHERE d.company_id` плюс `company_id = d.company_id` в каждом JOIN справочника: FK на `pl_categories`, `"counterparty"` и `project_directions` компанию не несут, поэтому строка с чужой ссылкой отдаёт `NULL` вместо чужого названия. Закреплено тестами `testExcludesOtherCompanyOperations` и `testDoesNotLeakForeignCompanyReferenceNames`.
- `amount` остаётся строкой (`NUMERIC(15,2)`); `project` — значение операции с фоллбэком на документ, как его показывает экран; `counterparty` — контрагент документа (у операции он всегда тот же, см. «Один документ ОПиУ — один контрагент»).

### Finance: справочники документа ОПиУ — только своей компании

- `Document` и `DocumentOperation` держат инвариант: контрагент, проект, основание ДДС (`CashTransaction`) и статья ОПиУ — компании документа. Сеттеры, `Document::addOperation()` (операцию форма и импорт заполняют до привязки), `DocumentOperation::setDocument()` (синхронизирует обе стороны связи — операция попадает в коллекцию документа) и `Document::setCompany()` (с откатом) бросают `App\Finance\Exception\DocumentForeignReferenceException` (`getReference()`, `getReferenceId()`); `null` разрешён. Сравнение — по id компании. Гидрация из БД сеттеры не вызывает.
- FK компанию не несут, поэтому без инварианта чужое название показали бы `show`, `edit`, `copy`, JSON документа и «Удалённые», а регистр ОПиУ разнёс бы сумму по чужой статье. Списки вкладок дополнительно присоединяют справочники только своей компании — на случай строк, записанных в обход сущности.
- ЦФО (`responsibilityCenterId`) — строковый id без связи, сущность его не проверяет; путь записи — форма (активные ЦФО компании и те, что уже стоят в документе) и `FinanceDocumentResponsibilityCenterNormalizer`.
- `CashTransactionController::createPnlDocument` ловит исключение: `logger->error` с `companyId` и flash вместо 500 (испорченная статья ДДС или справочник операции ДДС).

### Finance: один документ ОПиУ — один контрагент

- Источник правды — `documents.counterparty_id`. `document_operations.counterparty_id` — копия, которую ведёт только агрегат: `DocumentOperation::inheritCounterparty()` (`@internal`) читает значение своего документа; его вызывают `DocumentOperation::setDocument()` (а значит и `Document::addOperation()`) и `Document::setCounterparty()` — для всех операций. Публичного сеттера контрагента у операции нет, поэтому операцию с контрагентом, отличным от шапки, через сущность не построить.
- Формы: поле `counterparty` — только у `DocumentType` (шапка). `DocumentOperationType` поля не имеет.
- Команды: контрагент — только `CreatePLDocumentCommand::$counterpartyId`; у `CreatePLDocumentOperationCommand` его нет. Пути из ДДС (`FinanceFacade::createDocumentFromCashTransaction`, `CashTransactionToDocumentService`), копия документа и займы задают контрагента только шапке.
- Исторические расхождения выровнены миграцией `Version20261029120000` (бэкап — `document_counterparty_repair_backup`). Чтения `op.counterparty ?? document.counterparty` в списках, журнале, `show` и RawPl-отчёте дают то же значение.

### Finance: сверка регистра ОПиУ с документами

- `app:finance:verify-pl-register [--company=UUID] [--from=Y-m-d] [--to=Y-m-d]` (`VerifyPlRegisterCommand`) ничего не пишет: окно компании пересчитывается в памяти `PLRegisterUpdater::calculateRows()` — тот же отбор документов (активные, неудалённые) и та же агрегация, что у `recalcRange()`, — и сравнивается с `PLDailyTotalRepository::findRowsForRange()` по ключу частичных unique-индексов (день, статья, проект, ЦФО). Обход — компании из `PLRegisterCompanyRangesQuery` (есть активные документы или строки регистра), окно — по календарным месяцам; месяц читается одним снимком (`REPEATABLE READ`, откат, прежний уровень изоляции восстанавливается), после месяца `clear()`. Расхождение со статьёй — exit 1 и один агрегированный `error` «PL register differs from documents» (счётчики, ID компаний); cron 07:44.
- Строка — `Application\DTO\PLRegisterRow`, суммы — decimal-строки с двумя знаками, как их пишет пересчёт; сравнение — `bccomp`.
- Exit code ≠ 0 — есть строки «нет в регистре», «лишние со статьёй» или «расходятся суммы». Строка без статьи, которой нет в документах, — след `DeletePLCategoryAction` (суммы удалённой статьи переносятся в «без статьи»): печатается отдельно и сверку не валит.
- На проде — через `codex-console` (блок команды в `docs/maintenance/codex-console.sh`, аргументы только `--company`/`--from`/`--to` строгого формата).

### Finance: пересчёт регистра ОПиУ — транзакция и блокировка

- `PLRegisterUpdater::updateForDocument()` / `recalcRange()` заменяют окно (DELETE → чтение активных документов → upsert) в `Connection::transactional()` под `PLDailyTotalRepository::acquireRecalculationLock()` — `pg_advisory_xact_lock(hashtext('pl_register'), hashtext(company_id))`. Во внешней транзакции вызывающего DBAL вкладывает её точкой сохранения, блокировка держится до внешнего commit; без внешней транзакции окно всё равно заменяется атомарно. Собственного `flush()` нет: записи регистра — DBAL, UnitOfWork вызывающего сохраняет вызывающий (до вызова — документ читается из БД).
- Ключ повтора создания и копии — `idempotencyKey` (UUIDv7) запроса `POST /api/finance/documents`, он же ID документа: один на открытую форму. Повтор с теми же данными — 201 с тем же id, с другими — 409 `document_already_saved` (`DocumentFingerprint`). `CreateManualDocumentAction`: документ компании с этим ID уже есть — возвращается он (сброс кэша повторяется); гонку останавливает PK — проигравший проверяет DBAL-запросом владельца ключа и читает документ свежим EntityManager, ключ чужой компании — исключение.
- Документ и регистр — один commit: `CreateManualDocumentAction` (создание и копия, `POST /api/finance/documents`), `UpdateManualDocumentAction` (правка, `PUT /api/finance/documents/{id}`, прежний и новый день), `SoftDeleteDocumentAction`, `RestoreDocumentAction`, `DeletePLDocumentAction`, `CreatePLDocumentAction` (`FinanceFacade::createPLDocument()`; в транзакции закрытия месяца маркетплейса — точка сохранения) — все `wrapInTransaction`; Cash-пути — см. «Cash: документ ОПиУ из транзакции ДДС». Контроллеры `Controller/Api/Document` и `PLCategoryController` (`SavePLCategoryAction`) не пишут сами.
- Правка, удаление и восстановление документа с основанием ДДС берут строку транзакции под `PESSIMISTIC_WRITE` и `refresh()` — распределённая сумма и проверка остатка считаются по свежей коллекции документов. Правка перечитывает транзакцию, соседние документы и их операции (`refresh()` по одному: перечитанная коллекция иначе гидрирует их из identity map со старыми суммами), но не сам документ — он несёт несохранённые правки формы. Строка документа берётся `FOR UPDATE` после строки транзакции (`DocumentRepository::lockStoredState()`), и сохранённое состояние полей ручной правки (день, статус, тип, проект, ЦФО, номер, описание, контрагент, операции без учёта порядка: сумма, статья, проект, ЦФО, описание) сверяется с загруженным формой (исходные данные UnitOfWork): параллельная правка того же документа или его удаление — отказ `DocumentConflictException` («Документ изменён другим пользователем», 409 `document_changed`), документ открывают заново. Правку, сделанную после открытия страницы, ловит `version` запроса — отпечаток документа (`DocumentFingerprint`).
- Месячный снимок (`PLSnapshotBuilder::rebuildMonthly()`, команды `app:pl:snapshot:rebuild` и `app:finance:recalc-pl-register`) заменяет строки месяца компании (DELETE → upsert) в `Connection::transactional()` без `flush()` под `pg_advisory_xact_lock(hashtext('pl_monthly_snapshot'), hashtext(company:period))` (`PLMonthlySnapshotRepository::acquireRebuildLock()`); строка «без статьи» не множится ни при повторе, ни при параллельной пересборке (NULL в уникальном индексе различны).
- Смена движения статьи (`PLCategory.flow`) в форме (`SavePLCategoryAction`) и в импорте дерева (`ImportPLCategoryTreeAction`) пересчитывает строки регистра этой статьи за период её активных документов тем же commit — `PLRegisterUpdater::recalcForCategories()`; строки других статей и «без статьи» не трогаются. Документ статьи раньше `Company.financeLockBefore` — отказ `PLCategoryFlowChangeException`, нет курса ЦБ — `DocumentFxRateMissingException`; статья и регистр не меняются. Строка компании берётся `FOR SHARE` (дата закрытия периода не меняется до commit); взаимная блокировка — тот же отказ с просьбой повторить. Порядок здесь: строка `pl_categories` → строка компании → регистр. Любой пересчёт регистра берёт движение статей из БД под блокировкой регистра, поэтому документ, сохранённый параллельно со сменой движения, встаёт по новому.
- Порядок блокировок: источник (строка `cash_transaction`) → строка документа → регистр ОПиУ компании. Регистр-блокировку раньше строки транзакции ДДС не берёт никто.
- Кэш дашборда (`SnapshotCacheInvalidator`): пересчёт сбрасывает версию сам, но во внешней транзакции это раньше её commit — параллельный запрос мог бы закешировать старые суммы под новой версией. Владельцы сценария сбрасывают ещё раз после commit: Finance-экшены — `PLRegisterUpdater::invalidateCacheForCompanyId()`, Cash-экшены — `FinanceFacade::invalidatePLRegisterCache()`.

### Finance: документы ОПиУ в иностранной валюте

Правила утверждены Владельцем 16.12.2026 (`docs/tasks/pl-foreign-currency/plan.md`); менять их молча нельзя.

- `DocumentOperation.amount` — в валюте основания ДДС (`cash_transaction.currency`), у документа без основания — рубли. В рубли сумма переводится при чтении, в документе рубли и курс не хранятся.
- `Application\Service\DocumentRubValuation::forDocuments()` / `forPayments()` одним запросом берёт курсы (`CashFacade::getFxRateTable()`) и отдаёт `Application\DTO\DocumentRubRates`: сумма операции × курс ЦБ РФ, действующий на дату оплаты (`occurred_at`), округление до копейки по операции. Дата документа определяет только день ОПиУ. Валютных документов нет — запроса курсов нет.
- Возврат — `DocumentPlContribution::isRefund()`: деньги по основанию ДДС пришли по расходной статье или ушли по доходной, сумма операции положительна. Его вклад вычитается из своей статьи (курс — на дату возврата); отрицательная сумма — удержание внутри платежа, остаётся расходом. То же условие в DQL — `IS_REFUND` обоих репозиториев списков и в `PlOperationJsonExporter` (`refund`), на странице документа — `totalsOf()` в `finance/features/document/documentForm.ts`; менять вместе. Документ возврата не копируется: у копии нет основания.
- Регистр (`PLRegisterUpdater`) пишет рубли; курса на дату нет — `DocumentFxRateMissingException`, окно регистра откатывается. Списки в этом случае показывают сумму в валюте с пометкой, в рублёвый итог она не входит (`DocumentListTotalsDTO::$hasUnconverted`).
- `UpdateCashTransactionAction`: смена направления операции, её валюты или даты валютной операции пересчитывает в той же транзакции дни её неудалённых документов; день документа в закрытом периоде — отказ `FinancePeriodLockedException`.
- Копия валютного документа — ручной документ без основания, её суммы сразу в рублях по курсу оригинала. `app:finance:verify-pl-register` при отсутствии курса продолжает остальные компании и завершается ошибкой (`without_fx_rate`).
- Выгрузки: `document_operations_export_json` — `currency`, `amount_rub`; `document_export_json` — `currency`, `rate`, `operations[].amountRub`. `amount` остаётся в валюте оплаты.

### Finance: страницы документа ОПиУ

- `DocumentPageController` (`document_new`, `document_copy`, `document_edit`, `document_show`, `FINANCE_READ`) отдаёт оболочку `document/page.html.twig` с островом `finance-document` (entry `document_pages`, фича `finance/features/document`); страница — `data-page`. Чужой и удалённый документ — 404, правка и копия документа сделки или зарплаты — 403. JSON-файл — `DocumentJsonExportController` (`document_export_json`).
- API (`FINANCE_READ`): `GET /api/finance/documents/form` — варианты полей, `GET …/{id}` — документ, `GET …/{id}/copy` — заполнение копии (возврат, сделка, зарплата, валютный документ без курса — 422). Запись (`FINANCE_WRITE`, `X-CSRF-Token` от `finance_documents_api`): `POST /api/finance/documents`, `PUT …/{id}`. Доступные действия — `actions` ответа.
- Поля проверяет `DocumentType` через `Infrastructure\Http\DocumentForm`; операции правки связаны с сохранёнными по `id`. Ошибки полей — 422 `validation_failed`, ключи `operations[N].amount` по номеру строки запроса; правило домена — 422 `domain_rule_violated`.
- Общее для React-страниц записи: `shared/lib/useLeaveGuard`, `shared/ui/LoadState`.

### Finance: списки «Документы ОПиУ» и «Операции»

- JSON API журнала: `GET /api/finance/documents`, `/api/finance/documents/operations`, `/api/finance/documents/deleted` (`FINANCE_READ`). `DocumentJournalQuery` возвращает `DocumentJournalPage` с готовыми строками, итогом полной выборки, нормализованными фильтрами и справочниками. Если страница вышла за пределы выборки, возвращается первая. Активные вкладки помнят состояние через `DocumentListState`: атомарная запись в существующий Redis отдельным ключом хэша сессии, пользователя и компании, TTL 14 дней; более ранний HTTP-запрос не перезаписывает результат более позднего, старое состояние читается из PHP-сессии при отсутствии нового ключа. Удалённые поддерживают фильтр `category`. `DELETE /api/finance/documents/{id}` и `POST /api/finance/documents/{id}/restore` (`FINANCE_WRITE`, `X-CSRF-Token` от `csrf_token('finance_documents_api')`) вызывают существующие `SoftDeleteDocumentAction` / `RestoreDocumentAction`; повтор успешного действия — 204, чужой документ — 404.
- Вкладки раздела: `document_index` (`GET /documents/`, документы), `document_operation_index` (`GET /documents/operations`, одна строка — одна `DocumentOperation`), `document_deleted_index` (`GET /documents/deleted`). `DocumentJournalPageController` отдаёт Twig shell `document/journal.html.twig` с React-островом `finance-documents` (entry `documents_page`, фича `finance/features/documents-list`). У операций и удалённых `priority: 10`: их пути должны быть выше динамического `document_show`. React хранит фильтры и страницу в URL, получает JSON API, отменяет устаревшие запросы и после действий перечитывает текущую выборку.
- Фильтры обеих вкладок — один `DocumentListDTO::fromQuery()` с одними именами параметров (`q`, `dateFrom`, `dateTo`, `direction`, `type`, `status`, `number`, `counterpartyId`, `projectDirection`, `responsibilityCenter`, `category`, `includeChildren` (статья со вложенными, `PLCategoryRepository::findSubtreeIds()` — только статьи компании), `amountFrom`, `amountTo`, `limit` 20/30/50); мусор в параметре = «фильтр не задан». Ссылки вкладок переносят фильтры друг другу.
- Вкладка документов (`DocumentRepository::findByCompany()` / `summarizeByCompany()`): условия на операции — `EXISTS`, документ гидрируется со всеми операциями; направление, статья и сумма — условия на одну и ту же операцию.
- Вкладка операций (`DocumentOperationRepository::paginateForList()` / `summarizeForList()` / `marketplaceBucketSums()` / `countByDocuments()`): компания — через join документа (`IDENTITY(d.company)`), удалённые документы не входят; проект, ЦФО и контрагент — значения операции, иначе документа (как в `PLRegisterUpdater`); направление — природа операции (flow статьи, у `NONE` — знак суммы). Fetch-join только связей «к одному»: `d.operations` не присоединяется.
- Справочники обеих вкладок (статья, контрагент, проект, основание ДДС) присоединяются с условием `IDENTITY(x.company) = :companyId`: FK компанию не несут, испорченная ссылка на справочник чужой компании гидрируется пустой — чужое название не показывается, не ищется и не входит в итог (как в JSON-выгрузке; тест `testForeignReferenceNamesDoNotLeakOnEitherTab`).
- Деньги строк и итога — правила регистра ОПиУ: `DocumentPlContribution::forDocument()` (строка документа) и `::forOperation()` (строка операции). Обычный документ — модуль операции; `marketplace_pl` — значение для отчёта: в доход `amount`, в расход `−amount` (`DocumentPlContribution::contribution()`), итог статьи бывает отрицательным; сумма строк равна итогу. Итог — `DocumentListTotalsDTO::fromAggregates()` по валютам; рублёвый итог с валютными операциями — `DocumentRubValuation::addForeign()` по `listForeignOperations()` того же отбора, суммы в валюте остаются справочно (`others()`).

### Finance: таблицы отчёта ДДС по валютам

- Страница `report_cashflow_index` рисует по таблице на каждую валюту из `visibleCurrencies` в payload `CashflowReportBuilder::build()`: валюты с ненулевым входящим остатком или операциями компании за период (в том числе без статьи; фильтры Проекты/ЦФО на список не влияют), `RUB` первой, остальные по коду; если пусты все — все валюты. JSON-выгрузка и публичное API читают `openings`/`closings` и от списка не зависят.
- Шапка карточки с кодом валюты выводится, когда таблиц несколько или единственная таблица не в рублях; у рублёвого отчёта в одной валюте шапки карточки нет. Пояснение, что суммы в разных валютах не складываются, — только когда таблиц больше одной.
- Корневые статьи потока `TECHNICAL` выводятся последним разделом «Переводы и конвертации» перед сальдо на конец, независимо от `sort`. Пересчёта между валютами нет: конвертация — выбытие в одной таблице и поступление в другой.

### Finance: отчёт ДДС в рублях по курсу ЦБ РФ

Правила утверждены Владельцем 13.12.2026 (`docs/tasks/cashflow-report-rub/TASK.md`); менять их молча нельзя. Валюта отчёта — рубль у всех компаний, настройки нет.

- Вид задаёт `CashflowReportParams::$inRub`. `CashflowReportRequestMapper` включает его только для страницы `report_cashflow_index` (`allowRubView`), по умолчанию; `view=currencies` — вид «по валютам». JSON-выгрузка, публичное API и сверка с дашбордом всегда в исходных валютах.
- `CashflowReportBuilder::build()` пересчитывает отчёт, когда вид запрошен и у компании есть иностранная валюта (счёт с ненулевым входящим остатком или операция периода — `rubSwitch` в payload). Тогда `visibleCurrencies`, `openings`, `closings`, итоги статей и матрица Проект×ЦФО — только в `RUB`, а `rub` несёт `fxDifference` (по периодам), `accounts` (остатки счетов на конец: название, валюта, остаток, курс, эквивалент) и `control`.
- Пересчёт — `Report\Cashflow\CashflowRubValuation`: поток = сумма строки разбивки × курс ЦБ, действующий на дату операции (`FxRateTable::rateOn()`), округление до копейки half-up на каждой строке. Иностранная нога кросс-валютного перевода (`cash_transfer`, не удалён) оценивается рублёвой суммой парной ноги — пара даёт ноль, отличие курса сделки от курса ЦБ уходит в курсовую разницу. Пара обычных операций с технической статьёй идёт по курсу ЦБ и в ноль не сходится.
- Сальдо периода = Σ по валютам (остаток в валюте × курс): на начало — курс дня перед периодом (у первого периода — дня перед началом отчёта, а не календарного периода), на конец — курс последнего дня периода; для будущей даты — последний известный. Остатки в валютах — те же, что в виде «по валютам»: входящие остатки счетов плюс операции со статьёй. Сальдо на конец периода равно сальдо на начало следующего.
- Курсовая разница периода = сальдо на конец − сальдо на начало − потоки периода в рублях. Сальдо и разница считаются по компании; фильтры Проекты/ЦФО сужают только статьи.
- `control`: `transfersNet` — сумма технических статей за отчёт (ноль, если все конвертации заведены переводами); `discrepancy` = `closing` − `accountsTotal` — расчётное сальдо против остатков счетов из регистра на конец отчёта (не ноль, когда есть операции без статьи).
- Курса нет (валюта без курса ЦБ, дата раньше первого загруженного, таблица `fx_rate` пуста) — `FxRateMissingException`: отчёт остаётся в виде «по валютам», `rubUnavailable` несёт валюту и дату. Единица, ноль или более поздний курс не подставляются; нулевой сумме курс не нужен.
- Страница: переключатель «В рублях / По валютам» в фильтрах (`_filters.html.twig`, кнопки `data-pl-set="view"`) — только при `rubSwitch`; скрытое поле `view` и параметр в ссылке сброса фильтров несут выбор «по валютам» и через период без иностранной валюты, где переключателя нет; у компании без иностранной валюты страница прежняя. Контроллер передаёт `rubRequested` — выбранный вид: он остаётся «в рублях» и при откате, чтобы отчёт пересчитался, когда курс появится. В виде «в рублях» `_table.html.twig` выводит пояснение о курсе и строку «Курсовая разница» перед сальдо на конец, `_balances.html.twig` — остатки счетов на конец (валюта счёта, курс, рубли) и контроль. Расхождения контроля и причина отката — текстом на странице (`alert-warning`), не в подсказке.

### Finance: переход из отчёта ДДС в «Транзакции ДДС»

- Ненулевая сумма статьи в отчёте ДДС (`report_cashflow_index`, макрос `render_category`) — ссылка на `cash_transaction_index` с фильтрами ячейки: `categoryId`, `includeChildren=1` (только у статьи с вложенными), `dateFrom`/`dateTo` — границы колонки, обрезанные периодом отчёта, `currency` — валюта таблицы (в виде «в рублях» не передаётся: в сумме ячейки операции всех валют). JS отчёта (`assets/pages/cashflow_report.js`) открывает ссылку двойным кликом по ячейке, одиночный клик мышью гасит; клавиатура, касание, Ctrl/Cmd и средняя кнопка — как у обычной ссылки.
- База ссылки — `drilldown` в payload `CashflowReportBuilder::build()`: `projectIds` (уже раскрытые дочерние направления) и `centerIds` (в том числе legacy `responsibilityCenterId`), только когда фильтр отчёта активен; `null` в режиме сверки с дашбордом — там отчёт исключает переводы и технические статьи, список так не фильтрует, и ссылок нет. Сальдо ссылок не имеет.
- Фильтры списка (`CashTransactionFilters`, общие для экрана и экспорта): `includeChildren=1` — `categoryId` вместе с поддеревом статьи своей компании (`CashTransactionRepository::categoryWithDescendantIds()`); `projectIds`/`centerIds` — UUID через запятую, `IN` по `t.projectDirection`/`t.responsibilityCenterId`; невалидный UUID — flash и redirect. Списки строкой, а не `[]`: контракт фильтров — `array<string, string|null>`.
- Список показывает полную сумму операции: у операции с разбивкой по нескольким статьям строка больше доли в ячейке, набор операций при этом совпадает.

### Finance: responsibility-center fact-schema expansion

- Stage 7.5 adds nullable scalar `responsibility_center_id` UUID columns to `cash_transaction`, `documents`, `document_operations`, and `pl_daily_totals`. Each column has a restrictive FK to Company-owned `financial_responsibility_centers`.
- Stage 7.6.2 connects `CashTransactionService` and `CashFacade` to `CashTransactionResponsibilityCenterResolver`. New core Cash/facade-created transactions with empty project/ЦФО receive the company `PROJECT_GENERAL × CFO_GENERAL` pair; explicit pairs are accepted only when active and allowed. The existing manual Cash form exposes the scalar ЦФО choice so its existing project field can submit a complete pair. Duplicate facade branches return before pair resolution and never rewrite existing classification.
- Stage 7.6.4 keeps file, 1C client-bank, and bank-provider imports on their direct `CashTransaction` writer paths to preserve existing duplicate, overwrite, preview, batching, logging, cursor, and balance behavior. Each import resolves the company system pair once and applies it only to newly persisted transactions. Existing 1C overwrite rows keep their stored Project×ЦФО. Dynamic project→ЦФО filtering, Finance Entity mappings, and P&L writes remain deferred to later approved units.
- Stage 7.7.1 maps the already deployed nullable scalar `responsibility_center_id` columns on `Document`, `DocumentOperation`, and `PLDailyTotal`. `FinanceResponsibilityCenterPairValidator` reuses the Company responsibility-center facade to validate only complete Project × ЦФО pairs; `NULL` ЦФО remains valid for legacy facts. No Finance writer or P&L aggregation key is switched in 7.7.1.
- Stage 7.7.2 propagates Cash transaction ЦФО into newly created Finance `Document` and `DocumentOperation` rows. Manual Finance document forms expose a scalar ЦФО choice and validate Project × ЦФО server-side; operation-level pair overrides document-level pair, while missing operation project/ЦФО inherits from the document. New manual rows with an empty pair default to company `PROJECT_GENERAL × CFO_GENERAL`; unchanged historical incomplete or archived current pairs remain saveable. Marketplace `createPLDocument()` callers still pass `NULL` ЦФО unless a later contract stage explicitly supplies it.
- Stage 7.7.3 switches new document-driven `pl_daily_totals` writes to the `Project × ЦФО` aggregation key. `PLRegisterUpdater` groups by operation ЦФО, falls back to document ЦФО, and keeps `NULL` as the legacy unallocated bucket. The storage contract uses two partial unique expression indexes: categorized rows key by `company_id × pl_category_id × date × project_direction_id × COALESCE(responsibility_center_id, zero-uuid)`, while uncategorized rows key by `company_id × date × project_direction_id × COALESCE(responsibility_center_id, zero-uuid) WHERE pl_category_id IS NULL`. `pl_category_id` still uses default PostgreSQL nullable semantics; no `NULLS NOT DISTINCT` is used. Category deletion merges affected daily totals into the uncategorized bucket before removing the category so the partial unique index is not violated. Reports without a ЦФО dimension continue to read summed totals.
- Stage 7.7.4 adds the read-side `responsibilityCenterId` filter to P&L preview, preview JSON, and public P&L JSON endpoints. `PlReportCalculator`, grid builder, project comparison builder, and `PLDailyTotalFactsProvider` pass the optional ЦФО filter through to `pl_daily_totals`; invalid or foreign ЦФО ids are ignored at controller boundaries. Project comparison can now show project columns scoped to one selected ЦФО. Raw P&L debug output displays Project and ЦФО for document operations and daily totals. No historical rebuild or data backfill is performed.
- The P&L Preview UI/JSON additionally accepts `quarter`, `projectDirectionIds[]`, and `responsibilityCenterIds[]`. The legacy `dimensionFiltersPresent` marker applies to both lists; the filter card uses `projectFiltersPresent` and `responsibilityCenterFiltersPresent` so an empty selection is tracked independently for each dimension. Lists are validated against the active company; selected project subtrees are deduplicated before facts are summed, and the project comparison total is calculated from their union. `null` remains the unfiltered/all state (including legacy unallocated ЦФО facts), while an explicit empty list returns no matching facts. Submitting every active choice is normalized to `null`, so the visible «all selected» state remains identical to the default periods report and retains unallocated facts. When a tracked dimension has no active choices, a list omitted under its marker is an explicit empty selection and returns no facts; the UI writes `projectFiltersPresent=all` for all projects and omits the ЦФО marker for all centers. In the projects layout any plural request switches `Итого` to the deduplicated union of selected project columns. Legacy singular Preview parameters remain compatible. Public P&L endpoints keep their existing `day|week|month` and singular-filter contracts.
- Stage 7.8.1 adds the same optional read-only ЦФО filter to the existing ДДС cashflow report and public cashflow JSON/CSV endpoints. `CashflowReportRequestMapper` resolves active company-owned `responsibilityCenterId` values through `FinancialResponsibilityCenterFacade`; invalid, archived, or foreign ids are ignored. `CashflowReportBuilder` filters transaction category totals by `CashTransaction::responsibilityCenterId` when selected, while account opening/closing balances remain company-wide because account balances are not stored by ЦФО. The default unfiltered report remains unchanged and includes legacy `NULL` rows.
- Stage 7.8.2 adds an additive read-side Project × ЦФО matrix to the existing ДДС cashflow report and JSON payload. `CashflowReportBuilder` groups the selected transaction row set by project, responsibility center, currency, and existing period buckets; inflows stay positive and outflows negative. The UI renders the same matrix in both directions (`ЦФО → проекты` and `Проект → ЦФО`). Legacy `NULL` ЦФО rows appear as `Не задано`; missing projects appear as `Без проекта`. Account balances remain company-wide and no historical recalculation is performed.
- The cashflow UI, protected JSON export, and public JSON/CSV endpoints additionally accept `projectDirectionIds[]` and `responsibilityCenterIds[]`, with independent `projectFiltersPresent` and `responsibilityCenterFiltersPresent` markers for explicit empty selections. Both lists are validated against the active company and combine with AND; selected project subtrees are deduplicated before filtering transactions. `null` remains the unfiltered/all state and includes legacy unallocated transactions, while an explicit empty list returns no movements. A partial project or responsibility-center selection excludes the corresponding legacy `NULL` movements (`Без проекта` / `Не задано`). A marker submitted for an empty catalogue is also an explicit empty selection; the UI writes a dimension only when it is restricted: «all» is the absence of both marker and list, so saved links include later projects and centers. Selecting every available choice normalizes to `null`. A plural responsibility-center marker or list takes precedence over a simultaneous singular `responsibilityCenterId`; the legacy response field contains the selected id only when exactly one plural center remains. Existing `from`, `to`, `group`, and singular `responsibilityCenterId` requests remain compatible; account opening/closing balances remain company-wide.
- The protected cashflow UI and JSON export support the opt-in reconciliation scope `reconcile=dashboard&activity=<operating|financing|investing|all>&currency=<FiatCurrency>`. It uses the dashboard period and gross split aggregator rules: one currency, no transfers, no deleted movements, no technical categories, and no unallocated category for a specific activity. Project/ЦФО filters are ignored in this scope. Account opening/closing balances keep the existing company-wide report semantics: archived accounts and all categorized movements in the selected currency, including transfers and technical categories, remain included, so balances may differ from both the filtered movement rows and the active-account dashboard balance. Public cashflow JSON/CSV ignore all three reconciliation parameters and keep their existing contract.
- The expand migration performs no fact backfill, classification inference, or P&L rebuild. Existing rows remain `NULL` and later UI/report stages interpret that state as `Не распределено`.
- Stage 7.5 originally left `pl_daily_totals` uniqueness unchanged; Stage 7.7.3 is the reviewed switch point. Stage 7.11 removed the temporary runtime old-schema detection after production migration acceptance, so the runtime writer now requires the Project × ЦФО indexes. `old code / new schema` is not a supported rollback mode after the switch migration because the old writer targets the removed project-only unique key; rollback requires a reviewed forward-fix or redeploying Stage 7.7.3-compatible code. The migration locks `pl_daily_totals` before duplicate guards and is forward-only because restoring the old project-only unique key can collapse separate ЦФО buckets.

### `PLCategoryFacade` (`src/Finance/Facade/PLCategoryFacade.php`)

```php
// Дерево категорий в виде DTO (для ChoiceType в формах)
// @return PLCategoryDTO[]
getTreeByCompanyId(string $companyId): array

// Дерево категорий в виде Entity (legacy: для EntityType пока Loan не мигрирован на string $plCategoryId)
// @return PLCategory[]
findTreeEntitiesByCompanyId(string $companyId): array

// Найти одну категорию по ID с проверкой принадлежности компании
findByIdAndCompany(string $categoryId, string $companyId): ?PLCategoryDTO
```
`PLCategoryDTO`: `id`, `name`, `level`, `parentId`, `sortOrder`, `code`, `type` (`PLCategoryType`), `flow` (`PLFlow`), `isVisible`.

### Finance: документы ОПиУ как начисления

`FinanceFacade::accrualCategories(companyId): list<AccrualCategory>` — статьи ввода, строки которых начисляются: входят в прибыль и
не относятся к себестоимости.

`FinanceFacade::accrualDocuments(companyId, from, to, ids?, after?, limit?): list<AccrualDocument>` — действующие документы
по дате и id, только чтение. `AccrualLine.effect` — изменение прибыли в рублях со знаком регистра (`DocumentPlContribution`).
Состав прибыли — `ProfitCategories`: статья обязана входить в «Чистую прибыль» ровно своей суммой. Коэффициент, вес, повтор, ставка
или условие в формулах — `AccrualDocument.manual`: как и сделка или валютная оплата, документ проводят вручную. Строки показывают его
сумму, `partial` — она известна не полностью (сложная формула, нет курса, строка без статьи). Формулы, замкнутые по кругу, дают `issue`. Прочитанные сущности отсоединяются от EntityManager.
`inProfit` определяет `ProfitCategories` по формулам дерева компании от кодов `NET_PROFIT` и `PROFIT_DISTR_TOTAL`: справочная
«Выручка с СПП» не входит. `costOfGoods` — ветка `COGS_PRODUCT`. Строка без статьи или проекта и дерево без
`NET_PROFIT` дают `issue` без строк.

### `FinanceFacade` (`src/Finance/Facade/FinanceFacade.php`)

```php
// Сверить сохранённый регистр с каноническим расчётом из документов, без записи.
// Сравнивает день/статью/проект/ЦФО, income и expense; строки без статьи
// игнорируются, как у verify-pl-register. Вызывающий владеет согласованным
// снимком; внутри ремонта — общей транзакцией и блокировкой пересчёта.
isPLRegisterConsistent(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to): bool;

// Создать PL-документ из внешнего источника
//
// ВАЖНО — семантика amount у DocumentOperation:
// - Для документов с type=marketplace_pl используется ЗНАКОВАЯ семантика:
//     отрицательная сумма = расход (charge),
//     положительная сумма = доход или сторно (storno) расхода.
//   PLRegisterUpdater::aggregateDocuments() уважает эту семантику без модуля:
//     nature == INCOME  → income  += signedAmount
//     nature == EXPENSE → expense += -signedAmount
//   income/expense статьи за день могут быть отрицательными (сторно больше
//   начислений, маркетплейс забрал компенсацию) — CHECK ≥ 0 снят.
//   Поток revenue: знак строки — по природе статьи (±|amount|), is_negative
//   маппинга продаж на знак не влияет; поток costs — знак is_negative/сторно.
// - Для остальных типов документов (CASHFLOW_*, TAXES, LOANS, PAYROLL и др.)
//   сохраняется legacy-семантика: amount всегда >= 0, направление
//   (income/expense) определяется по category.flow через nature, и в
//   pl_daily_totals идёт abs(amount).
createPLDocument(
    string $companyId,
    PLDocumentSource $source,
    PLDocumentStream $stream,
    string $periodFrom,
    string $periodTo,
    array $entries,
    ?string $projectDirectionId = null,
): string  // ID созданного документа

// Физически удалить технический PL-документ при переоткрытии месяца Marketplace.
// Не использовать для ручного удаления из UI.
deletePLDocument(string $companyId, string $documentId): void

// Создать Document + DocumentOperation из транзакции ДДС (без flush).
// Транзакцию передаёт вызывающий Action Cash (Finance не читает репозитории Cash).
// Бросает DomainException, если tx другой компании или не совпадает с командой / IDOR по сущностям
createDocumentFromCashTransaction(
    string $companyId,
    CashTransaction $tx,             // App\Cash\Entity\Transaction\CashTransaction
    CreateDocumentCommand $command,  // App\Cash\Application\DTO\CreateDocumentCommand
): string  // ID созданного Document

// Обновить PL-регистр за день документа (вызывать после flush в Action)
updatePLRegisterForDocument(string $documentId): void

// Сбросить кэш дашборда компании после commit транзакции, в которой вызывался
// updatePLRegisterForDocument() (сброс внутри транзакции виден раньше новых сумм)
public function invalidatePLRegisterCache(string $companyId): void

// Предпросмотр ОПиУ без записи: дерево статей компании со значениями по колонкам, как если
// бы суммы колонок провели документом marketplace_pl. Суммы — в знаке строк документа
// (после is_negative). Пустой список или повтор ключа колонки — InvalidArgumentException.
calculatePlPreview(
    string $companyId,
    \DateTimeImmutable $from,
    \DateTimeImmutable $to,
    array $columns,                 // list<Application\DTO\PlPreviewColumn(key, amountsByCategoryId)>
    ?string $natureBaseColumn = null, // колонка-итог: знак статьи по ней, остальные — линейные доли
): PlPreviewResult                  // rows: list<PlPreviewRow(values[columnKey])>, unplaced, warnings

// Дерево ОПиУ по колонкам из сумм в знаке значения отчёта (доход − расход): без перевода по
// flow, формулы/KPI/вес в родителе — тем же PlReportCalculator. Потребитель — Budget (итоги плана).
calculatePlTree(
    string $companyId,
    \DateTimeImmutable $from,
    \DateTimeImmutable $to,
    array $columns,                 // list<PlPreviewColumn(key, amountsByCategoryId)>
): PlPreviewResult

// Факт ОПиУ по месяцам года из pl_daily_totals одним GROUP BY: 'Y-m' → categoryId → сумма в знаке
// отчёта (доход − расход), нули отброшены. Проект и ЦФО — точное совпадение (без дочерних проектов:
// у дочернего своя пара и свой план); includeUnassignedCenter — к ЦФО добавить строки без ЦФО
// (Budget передаёт true для системного ЦФО «Общий»). Потребитель — Budget (план–факт, помощники).
getPlFactAmountsByMonth(
    string $companyId,
    int $year,
    ?string $projectDirectionId = null,
    ?string $responsibilityCenterId = null,
    bool $includeUnassignedCenter = false,
): array                            // array<string month, array<string categoryId, string amount>>

// То же для среза мультивыбора: проекты — списки точных id (поддерево разворачивает вызывающий),
// ЦФО — список; null — без фильтра по измерению, пустой список — пустой результат;
// includeUnassignedCenter — плюс строки без ЦФО. Потребитель — Budget (страница «План–факт»).
getPlFactAmountsByMonthForSlice(
    string $companyId,
    int $year,
    ?array $projectDirectionIds,     // list<string>|null
    ?array $responsibilityCenterIds, // list<string>|null
    bool $includeUnassignedCenter = false,
): array                            // array<string month, array<string categoryId, string amount>>

// Есть ли ненулевой факт ОПиУ за год хотя бы в одной ячейке «проект × ЦФО × статья × месяц»
// (встречные суммы разных пар не гасят друг друга). Потребитель — Budget («Заполнить из факта»).
hasPlFactInYear(string $companyId, int $year): bool

// Код строке ввода без кода (только persist, flush — у вызывающего). Код нужен формулам и шаблонам
// маппинга; отчёт ОПиУ берёт факт строки ввода по ID статьи и без кода. false — у статьи уже этот код.
// PLCategoryCodeAssignmentException: статьи нет у компании, не LEAF_INPUT, другой код, код занят.
assignPlCategoryCode(string $companyId, string $categoryId, string $code): bool
```

Предпросмотр (`Report\PlPreviewCalculator`) переводит сумму статьи в факт так же, как
`PLRegisterUpdater` для `marketplace_pl`: суммы статьи складываются со знаком, от итога берётся
модуль; flow INCOME → `+|S|`, EXPENSE → `−|S|`, без flow → `S`. С `natureBaseColumn` (Marketplace передаёт `total`)
направление берётся по сумме колонки-итога и применяется ко всем колонкам линейно: факт доли =
`±знак(S_итога) × S_доли`, доли складываются в итог (доля с обратным итогу знаком не становится
вторым расходом). Итог статьи 0 или статьи нет в итоге — доли со знаком документа, без модуля.
Без него каждая колонка считается как отдельный документ. Регистр берёт модуль в корзине
«день документа × проект», предпросмотр — по колонке за весь период. Дерево считает тот же
`PlReportCalculator` через `withFacts(InMemoryFactsProvider)` — регистр не читается. Сумма на
статье, которой нет в компании, которая не `LEAF_INPUT` или без `code`, в отчёт ОПиУ не попадает
(калькулятор берёт факты только у листьев по коду) и возвращается в `unplaced` с причиной
`PlPreviewUnplacedReason` (`category_not_found` / `not_leaf_input` / `no_code`); название чужой
статьи не раскрывается.

Ручное удаление на странице «Документы ОПиУ» является мягким: `Document` получает
`deleted_at`, `deleted_by` и `delete_reason`, а основные списки, отчёты и JSON-выгрузки
читают только неудалённые документы. `SoftDeleteDocumentAction` и
`RestoreDocumentAction` ограничивают поиск активной компанией, сохраняют операции
документа, пересчитывают связанное распределение транзакции ДДС и регистр ОПиУ за
день документа. Восстановление связанного с ДДС документа отклоняется, если его сумма
больше доступного остатка транзакции. Удалённые записи доступны на отдельной вкладке
`/documents/deleted`; просматривать, редактировать, копировать и экспортировать их как
активные документы нельзя.

Технический `FinanceFacade::deletePLDocument()` намеренно сохраняет физическую
семантику: его использует переоткрытие месяца Marketplace для удаления и повторного
построения производных документов.

## Модуль Ingestion

### Ingestion: tenant isolation

- Новые tenant-owned Ingestion entity должны лежать в `App\Ingestion\Entity`, иметь scalar `string $companyId` и реализовывать marker-интерфейс `App\Ingestion\Domain\TenantOwnedInterface`.
- Doctrine SQL Filter `company` применяется только если одновременно выполняются два условия: entity находится в namespace `App\Ingestion\Entity\*` и реализует `TenantOwnedInterface`. Legacy-модули и Ingestion entity без marker-интерфейса фильтр не затрагивает.
- HTTP-контекст с активной компанией: `CompanyFilterRequestSubscriber` включает filter и задаёт `companyId` из `ActiveCompanyService`.
- HTTP-контекст без активной компании: admin, неавторизованные страницы, страница выбора компании и другие non-workspace запросы не включают filter и не должны падать с 500 из-за отсутствия компании.
- Messenger-контекст: `CompanyFilterMiddleware` включает filter для сообщений `App\Ingestion\Message\CompanyAwareMessage`, берёт `companyId` из сообщения и восстанавливает прежнее состояние filter после обработки.
- Системные запросы без tenant-контекста должны осознанно выполнять `$em->getFilters()->disable('company')` или не включать filter. Это допустимо для maintenance/admin/batch операций, где требуется видеть данные всех компаний.

### Ingestion: raw storage

- `RawStorageFacade` — единая точка записи/чтения raw payload для нового Ingestion-модуля. Legacy raw-сущности Marketplace/Inventory/Ads не меняются.
- `RawStorageFacade::storeAndGetIds(RawBatch): list<string>` — та же запись, но возвращает скалярные id вместо `IngestRawRecord`. Для вызывающих из других модулей: `App\Ingestion\Entity\*` не пересекают границу модуля (`tests/Unit/Ingestion/Architecture/EntityBoundaryTest`). Внутри Ingestion используется `store()`.
- `IngestRawRecord` хранит только metadata: company/connection/shop/source/resource/external id, storage path, hash, byte size, fetched/sync timestamps и normalization status. Payload в БД не хранится.
- Payload записывается как canonical NDJSON, gzip-compressed, один файл на `RawBatch` chunk. Путь: `{company}/{source}/{shop}/{resource}/{yyyy}/{mm}/{dd}/{syncJobId}/{externalId}/{hash}.ndjson.gz`, чтобы несколько batch внутри одного sync job не перезаписывали друг друга.
- Dedup: перед записью сверяется SHA-256 hash canonical uncompressed NDJSON по `(companyId, source, resourceType, externalId)`. Совпавший hash обновляет `lastSeenAt`; новый object не создаётся.
- `app:ingestion:normalize-pending` is the cron safety net for raw records that remain `PENDING` after fetch/dispatch interruptions. It scans stale pending rows by `(normalization_status, fetched_at)` and re-dispatches `NormalizeRawRecordMessage`; it does not normalize inline.
- Storage seam общий для проекта: `App\Shared\Service\Storage\ObjectStorageInterface`. Default driver — `local`, он делегирует запись в существующий `StorageService`; S3 driver через Flysystem включается только явным `APP_OBJECT_STORAGE_DRIVER=s3` и `APP_OBJECT_STORAGE_S3_*`.
- Legacy-модули пока продолжают использовать `StorageService` напрямую. Их переезд на `ObjectStorageInterface` выполняется отдельными задачами, по одному модулю.
- **Retention — год горячего хранения, удаляет приложение** (`app:ingestion:raw:prune`, cron `50 5 * * *`). Lifecycle-правило провайдера не годится: оно видит только объекты и снесло бы их, не оставив признака, что нагрузка удалена НАМЕРЕННО, — `ReadRawRecordAction` падал бы невнятной ошибкой хранилища.
- **Удаляется НАГРУЗКА, строка остаётся** (`payload_pruned_at`, `Version20260902180000`). Первая версия удаляла пару «объект + строка», и это порождало класс гонок, каждая из которых закрывалась правкой очередной подсистемы: запись исчезала между проверкой и созданием `NormalizationIssue`, а дедуп при часовом опросе обновлял `lastSeenAt` у уже удалённой строки — свежая выгрузка терялась молча, потому что UPDATE задевал ноль строк. Дорого стоит объект, а не сотня байт метаданных. Со строкой на месте: указатели из `ingest_financial_transactions`, `ingest_order_status_events` и `ingest_orders.last_raw_record_id` разрешаются; чтение отвечает `RawPayloadPrunedException`, а не сбоем хранилища; дедупу есть что обновлять; а `StoreRawBatchAction::restorePayload()` возвращает нагрузку и снимает отметки, если та же выгрузка приедет снова — под блокировкой той же строки и строго в порядке «сначала объект, потом снятие отметки».
- Возраст считается по `lastSeenAt`, а не по `fetchedAt`. Дедуп при часовом опросе не создаёт новую запись, а обновляет отметку «видели»: удалив запись, скачанную год назад, но подтверждаемую каждый час, мы получили бы её обратно следующим же прогоном под новым идентификатором. Свежесть — это когда последний раз видели.
- **Три отметки и две фазы**, потому что объектное хранилище не транзакционно. `payload_pruned_at` — РЕШЕНИЕ удалить, коммитится ДО обращения к хранилищу; `payload_deleted_at` — объект действительно удалён. Одной отметки не хватало: она ставится в памяти, а коммит происходит после удаления объекта, и падение между ними откатывало бы решение при уже уничтоженных данных. Третья, `payload_deletion_attempted_at`, спасает очередь от голодания: она сортируется по времени попытки, иначе неустранимый объект вечно занимал бы её начало. Незавершённое состояние видимо и повторяемо: следующий прогон находит помеченные, но не удалённые, и доводит дело до конца — без этой выборки объект остался бы навсегда, ведь кандидатов ищут среди непомеченных. Backlog обслуживается ПЕРВЫМ и из общего бюджета прогона, иначе новые решения вытесняли бы его всё дальше.
- Отменить решение можно только при ЖИВОМ объекте. Состояние «решение принято, объект уже удалён, коммит не прошёл» достижимо, и слепая отмена вернула бы запись к виду «нагрузка есть» при отсутствующем объекте: чтение падало бы ошибкой хранилища, а проблема всё равно осталась бы без доказательства — только теперь молча. Если объекта нет, запись закрывается как очищенная, а `error` сообщает, что проблему придётся разбирать без доказательства.
- `bytesFreed` считает лишь объекты, которые к моменту удаления ещё были на месте: повтор после сбоя коммита подтверждает отсутствие, а не освобождает что-то ещё.
- Вторая фаза тоже идёт под блокировкой строки: повторная выгрузка могла вернуть нагрузку и снять отметки, пока прогон шёл к хранилищу. Чанк в ней меньше первой — внутри транзакции сетевые вызовы. Если удаление не удалось, отметка решения остаётся, а отметка удаления нет: следующий прогон повторит попытку, объект пока занимает место, его размер в освобождённые не идёт, путь уходит в лог, команда возвращает ненулевой код.
- Индексы retention строятся `CREATE INDEX CONCURRENTLY` отдельной нетранзакционной миграцией: `ingest_raw_records` горячая, и обычный `CREATE INDEX` остановил бы ingestion на время построения.
- Сырьё, на которое ссылается НЕРАЗОБРАННАЯ `NormalizationIssue`, не очищается: оно и есть то, с чего начинает разбирающий. Удержание проверяется ТРИЖДЫ и в разных местах, потому что «проблемы нет» — это отсутствие строки, а его блокировка сырья сама по себе не запрещает: при отборе кандидатов, под блокировкой в фазе решения и снова под блокировкой в фазе удаления — там появившаяся проблема ОТМЕНЯЕТ решение целиком. Замыкает протокол `RecordNormalizationIssueAction`: он блокирует ту же строку сырья перед созданием проблемы, поэтому две операции становятся последовательными. Удержание перепроверяется УЖЕ ПОД блокировкой строки сырья и отдельным запросом: `FOR UPDATE` защищает строку, но не отсутствие строки в таблице проблем, и условие внутри блокирующей выборки осталось бы снимком её собственного момента. **Гарантия ровно такая:** проблема, закоммиченная до перепроверки, всегда сохраняет свою нагрузку. Проблема, закоммиченная между перепроверкой и коммитом, нагрузки лишится — но не указателя: запись на месте и сообщает, когда нагрузка удалена. Это видимая деградация, а не тихая потеря, и именно ради неё строка переживает свою нагрузку. Состояние не вечное — закрытая проблема отпускает запись следующим прогоном, — но удержание считается отдельным счётчиком и попадает в `warning`: иначе «нечего удалять» и «удалять нельзя» выглядели бы одинаково.
- Указатели на сырьё в `ingest_financial_transactions`, `ingest_order_status_events` и `ingest_orders.last_raw_record_id` после retention ОСТАЮТСЯ разрешимыми: строка на месте. Недоступна только полезная нагрузка, и запись сама сообщает, когда её удалили.
- Удаление необратимо, поэтому умолчания у команды нет: `--dry-run` или `--execute`, ровно одно. `--limit` ограничивает длительность прогона; накопленное разбирается за несколько суток.
- Удержание считается ПО ПЛАНУ, до всякого исполнения, и включает удержания среди уже помеченного backlog: запрос удержаний смотрит только на непомеченные записи, и backlog выпадал из прогноза целиком. `pendingBytes` считает только то, что действительно освободится. Удержания, появившиеся ПОСЛЕ построения плана, идут отдельным числом (`heldAfterPlanning`) — сложить их вместе значило бы посчитать одну запись дважды на execute и не посчитать вовсе на dry-run.
- Восстановление после гонки уникального индекса (`recoverConcurrentDuplicate`) идёт ПОД ТОЙ ЖЕ блокировкой, что и обычная повторная встреча. Прежнее рассуждение «запись только что создана конкурентом, значит свежая» кодом не обеспечено: ветка не смотрит на `lastSeenAt`, а историческая выгрузка попадает под retention-предикат сразу.
- Повторная встреча сырья не восстанавливает нагрузку, если строки под блокировкой не оказалось: прежний откат на прочитанную ранее сущность писал объект без блокировки, а UPDATE задевал ноль строк — вызывающий получал «сохранено» при записи, которой нет, и в хранилище оставалась сирота.
- Очистка ОТКАЗЫВАЕТСЯ работать внутри уже открытой транзакции. Обе фазы опираются на то, что решение коммитится до обращения к хранилищу, а внутри чужой транзакции `wrapInTransaction()` даёт лишь вложенный уровень: «коммит» первой фазы ничего не фиксирует, и откат внешней транзакции после успешного удаления вернул бы строке вид записи с нагрузкой, которой уже нет. По этой же причине её тесты идут без DAMA-отката (`PostgresResetTestCase`): под ним они проверяли бы не ту семантику, которую защищают.
- Прогон retention и откат retention-миграций держат ОБЩУЮ advisory-блокировку (`pg_advisory_lock(6902180000)`). `ACCESS EXCLUSIVE` внутри транзакции защищает только собственный шаг, а между `down()` двух миграций блокировок нет вовсе — и прогон успевал пометить и удалить нагрузку ровно там: индексы уже сняты, а следующая миграция прерывается на своей проверке. Прогон берёт замок через `pg_try_advisory_lock` и, не получив, пропускает ночь с `warning`: откат — операция человека на минуты, а retention идёт каждую ночь.
- Откат миграции индексов идёт СВОЕЙ транзакцией под `ACCESS EXCLUSIVE` и обычным `DROP INDEX`, без `CONCURRENTLY`. Асимметрия с `up()` намеренная: долгая операция — построение индекса, ради неё `CONCURRENTLY` и нужен; удаление — операция над метаданными. А проверка и удаление обязаны быть одним решением: миграция нетранзакционная, и между `COUNT(*)` и `DROP` конкурентный `--execute` успевал закоммитить отметку.
- Откат обеих retention-миграций отказывается работать, пока есть хоть одна помеченная запись, и `Version20260902180000::down()` берёт `ACCESS EXCLUSIVE` ДО подсчёта: проверка и DDL иначе разнесены во времени, и прогон успевал закоммитить отметку между ними. Проверка стоит и в `Version20260902190000::down()`, потому что откат идёт от новых миграций к старым и снял бы индексы горячей таблицы раньше, чем следующая миграция прервалась бы.
- Сбой хранилища ловится как `\Exception`, а не `\Throwable`. `TypeError`, `AssertionError` и прочие `\Error` — дефекты программы: следующий прогон их не исправит, и превращать их в ожидаемый retry значило бы спрятать поломку за `warning` и вечным pending.
- Индекс backlog содержит ВЫРАЖЕНИЕ `CASE` из `ORDER BY`, а не только колонку времени попытки: планировщик не знает, что `CASE WHEN attempted IS NULL THEN 0 ELSE 1 END, attempted` — это `attempted NULLS FIRST`. Проверено на 200 000 помеченных записей запросом той формы, которую строит Doctrine: без выражения индекс не использовался вовсе (Parallel Seq Scan + top-N, 5899 буферов, 40 мс), с ним — Index Scan, 28 буферов, 0,2 мс. Именно Index Scan, а не Index Only: ORM гидратирует сущность целиком, и индекс даёт порядок с лимитом, а не покрытие.
- **План строится одинаково в обоих режимах.** Незавершённое прошлых прогонов идёт первым и из того же лимита, поэтому новые кандидаты отбираются по ОСТАТКУ бюджета, а `pendingRetries`/`pendingBytes` показываются отдельно от `candidates`/`candidateBytes`. Иначе dry-run описывал бы не тот прогон, который потом выполнится: он молчал бы о работе, которую execute сделает раньше всего, и обещал бы удалить кандидатов, до которых бюджет не дойдёт.
- Проблема на несуществующую в этой компании строку сырья НЕ заводится (`error`). Предикат удержания сопоставляет компанию, потому что блокируется пара `(компания, сырьё)`: проблема, не взявшая эту блокировку, протоколом не сериализована, и считать её удержанием значило бы позволить одному арендатору тормозить очистку другого.
- **В кроне стоит `--dry-run`.** Ночной прогон печатает, сколько записей и байт (`candidateBytes`) ушло бы, и ничего не удаляет. Переключение на `--execute` — решение Владельца на Production Gate: удаление необратимо и затрагивает production-аудит, а такое не должно включаться побочным эффектом выкатки стадии. Сначала настоящие цифры, потом решение.

### Ingestion: cursor and sync jobs

- `app:ingestion:reap-stale-jobs` (cron `52 * * * *`) переводит задачи, застрявшие в `OPEN`/`RUNNING` без движения дольше порога (по умолчанию 6 ч), в `FAILED` с причиной `stale_no_progress`. Без этого ресурс блокируется навсегда: `SyncJobRepository::findLatestForResource()` считает активной любую такую задачу **без ограничения по возрасту**, а `StartIncrementalAction` бросает на неё `ActiveBackfillExistsException`. Воркер, убитый по SIGKILL или OOM, не выполняет `finally`, и загрузка прекращается молча — `RunIncrementalCommand` засчитывает это как `skippedActive` и возвращает успех.

- `app:ingestion:run-incremental --resource=<type>` ограничивает обход одним ресурсом. Опция существует ради каденции: заказы обходятся раз в час, финансовые ресурсы — раз в сутки, и у каждой группы своя строка в `docker/cron/app.cron` (`39/41 * * * *` для заказов WB, `0 3 * * *` для остального; заказы Ozon `ozon_orders_fbo`/`ozon_orders_fbs` сняты 21.10.2026 — списки отправлений отключены Ozon, отправления грузит `ozon-fetcher`, `--resource` с ними даёт ошибку). Переводить общую команду на почасовой запуск нельзя: финансовые стратегии просыпались бы 24 раза в сутки без нужды. Неизвестное значение даёт пустой отбор и ноль задач, а не полный обход — опечатка в cron не должна тихо превращаться в обход всех ресурсов.
- Каденция принадлежит стратегии, а не крону: `IncrementalResourceStrategyInterface::cursorIsDue()` — единственный источник истины. `AbstractHourlyCursorIncrementalStrategy` пропускает курсор, обновлённый менее `$minIntervalMinutes` назад. По умолчанию 55, а не 60: порог намеренно меньше периода крона, потому что курсор пишется по фактическому времени воркера — при ровно часовом пороге прогон, завершившийся в 12:36, отодвигал бы следующий обход с 13:35 на 14:35, и ресурс молча становился двухчасовым. Лишний запуск крона безвреден: повторный обход окна идемпотентен.

- `IngestCursor` stores opaque cursor state for `(companyId, connectionRef, resourceType, shopRef)` and advances only through `UpdateCursorAction` / `SyncFacade::updateCursor`.
- `SyncJob` stores orchestration state for backfill, incremental, and manual sync runs. Parent backfill jobs are split into child chunk jobs; children are dispatched as `RunSyncChunkMessage` through `ingest_fetch`.
- `SyncJobStatus` owns the explicit state transition matrix. Entity methods reject invalid transitions and terminal jobs cannot be reopened.
- Repository reads require explicit `companyId`; the Doctrine `company` filter is an additional guard, not the only tenant boundary.
- `SyncFacade::startBackfill()` creates a parent job, splits it into 7-day chunks by default, and dispatches chunk messages after DB flush.
- `SyncFacade::startIncremental()` creates one non-windowed incremental job and dispatches one `RunSyncChunkMessage` after DB flush; the worker reads the shared cursor for that `(companyId, connectionRef, resourceType, shopRef)`.
- `RunSyncChunkHandler` resolves a `SourceConnectorInterface` through `ConnectorRegistry`, pulls one chunk, stores raw payload through `RawStorageFacade`, dispatches `NormalizeRawRecordMessage`, advances cursor, and finalizes the job.
- `ingest_fetch` uses the sync transport DSN for external source fetches; `ingest_normalize` uses the pipeline DSN for local normalization work.

### Ingestion: canonical finance layer

- `FinancialTransaction` is the canonical transaction record produced from normalized raw source rows. Natural key: `(companyId, source, externalId, type)`.
- **Boundary rule:** `FinancialTransaction` and all other `App\Ingestion\Entity\*` types must not cross a module boundary. Канонические транзакции наружу вообще не отдаются: `IngestionFacade::getTransactions` и его DTO удалены вместе с отменённой проекцией в ОПиУ. Остальные методы фасада возвращают read-only DTO из `App\Ingestion\Application\DTO`. Enforced by `tests/Unit/Ingestion/Architecture/EntityBoundaryTest`.
- Amounts are stored in minor units. Shared `Money` is signed and can represent positive, negative, or zero values; `TransactionDirection` (`IN`/`OUT`) remains the normalized flow classification. `Money` enforces one ISO-4217 currency per arithmetic operation.
- `operationGroupId` groups decomposed transactions from one source operation for audit and sum-control checks.
- `SystemCounterparty` is a global source dictionary (`source`, `name`, optional `inn`) for marketplace/system counterparties. It is not tenant-owned and is resolved by source during normalization; missing source rows leave `FinancialTransaction.counterpartyId = null` and are logged.
- `ExternalCategory` and `ExternalCategoryMapping` are global Ingestion dictionaries for marketplace source categories (`source`, `resourceType`, `scope`, normalized external key). They are intentionally not tenant-owned: Ozon/WB category names and base mappings are source-level semantics, while admin changes affect future normalization and metadata refresh across companies.
- `OzonAccrualType` (`ingest_ozon_accrual_types`) — глобальный справочник типов начислений Ozon `/v1/finance/accrual/types`: `type_id`, `name`, `description`, `first_seen_at`, `removed_at`. Не tenant-owned: версия у Ozon одна на всех продавцов. Заполняет `SyncOzonAccrualTypesAction` — `NormalizeRawRecordHandler` вызывает его после нормализации сырой записи `ozon_finance_accrual_types`; первичное заполнение и ручной прогон — `app:ingestion:ozon-accrual:sync-types [--company-id] [--dry-run]`. Пропавший тип помечается `removed_at`, не удаляется; время версии — `last_seen_at` сырой записи (повторно полученная прежняя версия дедуплицируется в DONE-запись, загрузчик всё равно отдаёт её на синхронизацию); версия старше применённой только добавляет новые типы; версия без валидных строк ничего не меняет. Разбор by-day: тип вне маппингов БД и каталога получает статью из справочника (`OzonAccrualDictionaryCategoryFactory` в `OzonAccrualCategoryTaxonomyResolver`): код `ozon_` + snake_case(`name`), при совпадении с кодом каталога — с суффиксом `_<type_id>`; название — `description` или `name`; группа — подтверждённая группа Ozon из отчёта кабинета, иначе правило подсказки с уверенностью `high`, иначе «Требует классификации»; всегда `known = false` и тот же запасной тип транзакции, что у `unknown()`, — естественный ключ транзакции не меняется, тип остаётся в очереди разбора. `ozon_unknown_<type_id>` — только для типа вне справочника. Имя по `type_id` по-прежнему берётся из сырья (`StoredOzonAccrualTypeNameResolver`).
- `CategoryGroup` (`ingest_category_groups`) — закрытый список групп статей источника (`code`, `label` как в маппингах, `ozon_label` — имя в отчёте кабинета, если иное); `CategoryGroupRule` (`ingest_category_group_rules`) — правила подсказки группы по `name + description` справочника (регулярное выражение без учёта регистра, `priority`, `confidence` high|medium, `active`). Оба глобальные, стартовый сид — `App\Ingestion\Domain\OzonCategoryGroupSeed` (миграция `Version20261018160000` вставляет те же UUID). `OzonAccrualGroupSuggester` применяет активные правила Ozon по `priority`, затем `id` (невалидное выражение или группа вне списка — пропуск с WARNING; ошибка PCRE во время работы — правило выключается до `reset()` с WARNING; результат кэшируется по тексту); статья из справочника получает группу подсказки только при `confidence = high`, `known` остаётся `false`.
- `OzonAccrualTypeGroup` (`ingest_ozon_accrual_type_groups`) — группа Ozon по `type_id` из отчёта кабинета «Детализация начислений» (xlsx). `app:ingestion:ozon-accrual:import-details-xlsx --company-id= --file= [--dry-run]` → `OzonAccrualDetailsXlsxReader` (колонки по названию) → `ImportOzonAccrualDetailsAction`: строки связываются с by-day той же компании по (дата, SKU, |сумма|) через `OzonAccrualByDayTypeLookupQuery`, однозначные совпадения голосуют за `type_id` пары «группа / тип отчёта»; пара подтверждена при ≥ 80% однозначных голосов у победителя, не менее 2 и не менее `min(3, строк пары)`; решение одно на `type_id` (подтверждённые пары одной группы — `confirmed`, разных — `conflict`, слабые пары не понижают). Таблица общая для всех компаний: прежнее подтверждение не перезаписывается ни конфликтом, ни другой группой — другая группа пишется спором (`disputed_*`) для админа. Индекс by-day агрегируется в SQL и только по суммам отчёта. Файл не сохраняется, в таблицу идут только агрегаты. В резолвере подтверждённая группа Ozon сильнее группы каталога, маппинга по умолчанию и подсказки; не применяется к ручному маппингу (`updated_by`) и маппингу компании; меняет только группу (`OzonAccrualCategory::withGroup`).
- `FinancialTransaction.listingId` and `listingSku` are nullable marketplace listing attribution fields. Missing or ambiguous listing matches must not block normalization.
- `ListingResolverInterface` resolves source-specific listing attribution from `MappedTransaction.sourceData`; implementations are registered with `app.ingestion.listing_resolver`. `OzonListingResolver` uses supplier SKU (`offer_id`/`item_code`) and marketplace SKU fallbacks. `WbListingResolver` резолвит по `nm_id`, затем по `supplier_article`, и намеренно ничего не создаёт — см. раздел «Ingestion: orders».
- `MarketplaceListingFacade` is the Ingestion-facing boundary to legacy Marketplace listing repositories. Ingestion must not query Marketplace entities directly outside this facade.
- `NormalizationIssue` is append-only for mapper failures, control-sum mismatches, unknown fields, and currency mismatches; resolving sets `resolvedAt`.
- Repository reads require explicit `companyId`; period reads use `toIterable()` for large verification ranges.
- `SourceConnectorInterface` is the per-source boundary for `discoverShops`, `pull`, and future `push`. Production connectors must be registered with `app.ingestion.connector`.
- `SourceMapperInterface` maps raw rows to `MappedTransaction` DTOs and control sums. Mappers are pure and registered with `app.ingestion.mapper`.
- Ozon accrual taxonomy replaces the generic `OTHER` fallback for known `NON_ITEM` fees. Every Ozon accrual normalization, forced or not, voids obsolete same-raw `(externalId, type)` components before control-sum verification, so changing `OTHER` to the semantic type cannot leave two active amounts; if the taxonomy later reverts, a same-raw replay may reactivate the previously voided natural key at the same source version. `app:ingestion:ozon-accrual:normalize-stored --include-done` is allowed only with `--execute-inline`; its queued mode is rejected because the replay flag would be lost. Maintenance entry points `app:ingestion:ozon-accrual:refresh-financial-verification` and `app:ingestion:ozon-accrual:reconcile-financial-projection` may reset selected records and normalize them without the force flag; the reconcile command also has a daily cron path with queued normalization. The unconditional same-raw Ozon voiding keeps all of these paths convergent. Ozon and WB inline force replay do not demote an already valid record to `PENDING` before the normalization transaction: interruption or mapper failure preserves its previous `DONE` projection, records the issue, and still returns a failed command outcome.
- Deployment does not rewrite rows directly, but the daily Ozon financial-projection reconcile job may automatically reprocess records selected by its health query after deployment. A complete historical repair still requires an explicitly scoped inline replay (`--company-id`, `--from`, `--to`, `--include-done`, `--execute-inline`) for the corresponding Ozon or WB command; running it outside an isolated local/test environment is a separate Production Gate.
- WB finance deductions preserve the provider reason in `sourceData`. `deduction > 0` maps to `ADJUSTMENT/OUT`, `deduction < 0` to `ADJUSTMENT/IN`; known voluntary goods compensation and warehouse disposal reasons also receive stable category code, label, and group metadata.
- `OzonSellerReportConnector` is the first production source connector. It supports `ozon_seller_daily_report` (`/v3/finance/transaction/list`) and `ozon_seller_realization` (`/v2/finance/realization`) through the Ingestion Ozon adapter. Legacy Marketplace Ozon jobs remain enabled until a later shadow/switch task.

### Ingestion: orders

- Заказы живут в `Ingestion` как `IngestOrder` / `IngestOrderItem` / `IngestOrderStatusEvent`. `Marketplace\Entity\MarketplaceOrder` не затрагивается: у него своя роль и своя запись.
- Нормализация заказов идёт **мимо** финансового `NormalizeRawRecordAction`: `NormalizeRawRecordHandler` ветвится по `OrderMapperRegistry::has(source, resourceType)` и зовёт `NormalizeOrderRawRecordAction`. `MappedTransaction` требует `type`/`direction`/`money`/`operationGroupId` — заказу это чуждо, поэтому у заказов свои DTO `MappedOrder`/`MappedOrderItem` и свой контракт `OrderMapperInterface` (тег `app.ingestion.order_mapper`).
- Статус хранится дважды: сырой строкой источника (`rawStatus`) и нормализованным `IngestOrderStatus`. Неизвестное значение источника даёт `UNKNOWN` и запись `NormalizationIssueKind::UNKNOWN_ORDER_STATUS`, а не `NULL`: `NULL` одновременно ломает данные и прячет факт поломки.
- Терминальность определяется в одном месте — `IngestOrderStatus::isTerminal()`. Дублировать предикат в запросах нельзя: три копии рано или поздно разойдутся.
- История append-only: `IngestOrderStatusEvent` не имеет публичных мутаторов. `IngestOrder::observeStatus()` возвращает `false` и не двигает статус, если наблюдение старше текущего `statusObservedAt` — статус не едет назад при перестановке сообщений.
- `IngestOrderScheme` (`FBO`/`FBS`) выводится из resourceType, а не из тела ответа: у Ozon схема задана эндпоинтом.
- Идентичность заказа — `(companyId, source, connectionRef, externalId)`. `connectionRef` обязателен: `posting_number` уникален в пределах кабинета продавца, а не глобально, и без него два кабинета Ozon одной компании слились бы в одну запись.
- Идентичность позиции — `lineKey` (пара `sku:<sku>|offer:<offerId>` плюс номер повторения этой пары), а не порядковый `lineNo`. Именно пара, а не один из идентификаторов: две строки с одним SKU и разными `offer_id` — разные предложения, и ключ по одному sku различал бы их позиционно. Позиционный ключ ломается при перестановке `products` в ответе источника: строка сохраняла бы прежние опознавательные поля, но получала количество, цену и листинг соседнего товара. `lineNo` остаётся порядком отображения и обновляется вместе с содержимым.
- Событие журнала уникально по `(companyId, orderId, rawRecordId, rawStatus)`. Устаревшее наблюдение не двигает статус заказа, поэтому «статус отличается от текущего» остаётся истиной навсегда — без этого ключа каждая перенормализация того же сырья дописывала бы копию.
- Строка, которую маппер не разобрал, становится `NormalizationIssueKind::MAPPER_FAILURE`, а не исчезает: курсор после нормализации уже уехал, и молчаливый пропуск — постоянная потеря, неотличимая от «заказов в окне не было». Дата заказа при этом никогда не подменяется временем загрузки.
- Связь с листингами хранится скалярами `listingId`/`listingSku`. Нерезолвленная позиция сохраняет `listingSku` при `listingId = null` — это видимая очередь на доразбор, а не потеря данных.
- **Wildberries: два потока, и оба нужны.** `wildberries_orders_marketplace` (`/api/v3/orders` + `/api/v3/orders/status`) знает состав заказа и обе оси статуса, но не показывает отмены, случившиеся позже. `wildberries_orders_statistics` (`/api/v1/supplier/orders?flag=0`) — поток ИЗМЕНЕНИЙ по `lastChangeDate`: приносит отмены и правки задним числом, но состава заказа не отдаёт. Сшиваются по `rid = srid`: оба потока приводят заказ к одному `externalId`, поэтому попадают в одну запись через общий ключ `(companyId, source, connectionRef, externalId)`.
- **statistics-api Wildberries работает в московском времени, а не в UTC.** Это проверено на данных: один и тот же заказ имеет `createdAt = 2026-08-30T19:18:04Z` в marketplace-api и `date = 2026-08-30T22:18:04` без зоны в statistics-api — ровно +3 часа. Поэтому `dateFrom` тоже отправляется московским, а разбор обеих форм живёт в одном месте — `WbOrderDateParser`. Две копии этого знания разошлись бы сдвигом заказов на три часа, и заметить это было бы нечем.
- **Денежные единицы у потоков WB разные.** `price` в marketplace-api уже в копейках (в выгрузке 195700 при цене 1957 ₽), `finishedPrice` в statistics-api — в рублях. Общей конвертации у них быть не может: прогон копеек через рублёвую формулу завысил бы цену в сто раз.
- Водяной знак `wildberries_orders_statistics` — максимальный `lastChangeDate`, а не время запроса: `flag=0` отдаёт поток изменений, и следующий обход обязан начаться там, где кончился предыдущий. Пустой ответ означает, что после курсора записей нет, и тогда курсор безопасно переезжает на время запроса — иначе окно росло бы бесконечно.
- **Свежесть статуса и свежесть снимка — разные отметки.** `IngestOrder.statusObservedAt` двигает только статус, `snapshotObservedAt` — только полный снимок (состав, цена, валюта). Потоки приходят вперемешку: частичное наблюдение из statistics может быть скачано позже, а разобрано раньше полного снимка из marketplace, и на одной отметке оно навсегда закрыло бы дорогу авторитетным полям. Сценарий строго последовательный и гонки не требует.
- Курсор `wildberries_orders_marketplace` встаёт на ПОТОЛОК окна — время начала обхода, замороженное на первой странице и перенесённое через все продолжения, — а не на время финального вызова. Длинная пагинация идёт минутами, и «сейчас» последнего вызова объявило бы прочитанным всё до этого момента, тогда как ранние страницы снимались раньше.
- Водяной знак statistics ограничен сверху временем запроса: одна ошибочно будущая отметка иначе стала бы курсором навсегда, а пустые ответы не смогли бы это исправить, потому что курсор назад не едет.
- **Полное наблюдение и частичное — разные вещи.** `MappedOrder::$itemsAuthoritative` разделяет их: полный снимок (Ozon, marketplace-api WB) заменяет состав заказа целиком, включая удаление исчезнувших позиций; частичное наблюдение (statistics-api WB) вправе добавить недостающую позицию, но не переписывать и не удалять чужие. Без этого поток, пришедший последним, стирал бы цену и состав, которых он попросту не видит, и снимок заказа зависел бы от порядка потоков.
- Владение полями между потоками WB: `externalOrderId` принадлежит marketplace (номер заказа WB), `gNumber` из statistics — другая сущность и живёт только в атрибутах. Цену позиции задаёт marketplace и только он: `finishedPrice` из statistics — цена после всех скидок в рублях, а `price` marketplace — цена продажи в копейках; они уходят в разные места (`IngestOrderItem.priceMinor` и атрибут заказа `finished_price_minor`), потому что одна колонка с двумя значениями меняла бы смысл в зависимости от того, какой поток заполнил запись.
- Атрибуты сливаются ПО ВЛАДЕЛЬЦУ ОСИ. `MappedOrder::$statusAttributes` (`is_cancel`, `cancelled_at`, `supplier_status`, `wb_status`, `is_cancellable`) меняются во времени и применяются только с принятым статусом; `MappedOrder::$attributes` описывают заказ как таковой и применяются со снимком. Одно общее условие означало бы, что более старый первый снимок запишет свои оси статуса поверх свежей отмены — заказ показывал бы `CANCELLED` рядом с устаревшими `wb_status` и `supplier_status`.
- **Три отметки наблюдения, а не одна.** `statusObservedAt` (nullable — статуса могло не быть вовсе), `snapshotObservedAt` (последний полный состав) и `partialObservedAt` (последнее частичное сообщение). Потоки сообщают о заказе РАЗНОЕ, и общая отметка теряла бы данные: частичное наблюдение без статуса отбрасывалось бы целиком, а наблюдение без статуса закрывало бы дорогу первому настоящему статусу, окажись тот старше по времени скачивания.
- Позицию частичное наблюдение добавляет, только если оно не старше последнего полного снимка: снимок описывает состав целиком, поэтому более раннее наблюдение не может знать о позиции, которой в нём нет.
- **Отсутствие статуса — не статус.** `MappedOrder::$statusObserved` отделяет «источник сообщил статус» от «источник промолчал». `isCancel = false` в потоке изменений WB говорит лишь «отмены не было», а `/api/v3/orders` без ответа `/orders/status` не говорит ничего; принять это за наблюдение значило бы затирать реальный этап жизни заказа — и крон ставит statistics ПОСЛЕ marketplace, так что затирало бы почти всегда.
- Схему частичное наблюдение уточняет, но не портит: распознанный тип склада заполняет `UNKNOWN`, а `UNKNOWN` никогда не затирает известную схему. Авторитетного снимка может не быть вовсе — заказы FBO в marketplace-поток не попадают.
- Денежные значения отбраковываются, если не помещаются в `BIGINT`: приведение длинной строки к `int` молча дало бы предельное целое, то есть другую сумму без единого признака ошибки.
- **Отметки наблюдения приводятся к зоне приложения перед сравнением и записью.** Колонки времени в схеме — без зоны, а Doctrine пишет отметку в её собственной зоне и читает обратно в зоне PHP: проверено, что `2026-09-01T10:00:00+00:00` уходит в базу как `10:00:00`, а возвращается как `10:00:00+03:00` — сдвиг 10800 секунд. Коннекторы берут время у `ClockInterface` (UTC), остальное приложение живёт в своей зоне, поэтому сравнение сохранённой отметки со свежей давало бы разницу в три часа и устаревшее наблюдение проходило бы как новое. Нормализация сделана в одной точке — `NormalizeOrderRawRecordAction`.
- Гранулярность сравнения отметок — СЕКУНДА. Стандартный тип `datetime_immutable` пишет `Y-m-d H:i:s` независимо от объявленной точности колонки, поэтому два наблюдения внутри одной секунды считаются одновременными и побеждает обработанное последним. Это зафиксировано тестом, а не подразумевается.
- Курсоры WB сериализуются с микросекундами. `DATE_ATOM` их отбрасывает, и водяной знак `11:30:00.123456` сохранялся бы как `11:30:00`: та же строка на следующем обходе снова оказывалась бы «новее курсора», и он вечно возвращался бы к той же секунде.
- `lastChangeDate` — обязательная часть протокола statistics: отсутствующая или неразбираемая отметка даёт `MalformedConnectorResponseException`. Молчаливый пропуск означал бы, что непустой испорченный ответ считается доказанным «изменений нет», и курсор закрыл бы непрочитанный участок окна.
- Схему заказа задаёт только принятый авторитетный снимок: запись мог создать частичный поток, который схемы не знал и оставил `UNKNOWN`.
- statistics-api не сообщает валюту, и она не подставляется: «наверное, рубли» — финансовое утверждение без основания. Для заказа, который есть и в marketplace, валюту даёт тот поток.
- `IngestOrderScheme::UNKNOWN` — синтетическое значение для случая, когда источник не сообщил схему в понятном виде. У WB схема выводится из названия склада строгим словарём; незнакомая строка не должна молча превращаться в настоящую схему, но и терять из-за неё заказ нельзя.
- `WbListingResolver` — ЧИТАЮЩИЙ, в отличие от `OzonListingResolver`: он не заводит недостающие листинги. Каталога WB в системе пока нет, а создавать карточку из одного `nmId` значило бы плодить пустышки, неотличимые от настоящих. Порядок поиска — `nmId` (SKU маркетплейса), затем артикул продавца: первый присваивает WB и он уникален, второй задаёт продавец и может повторяться.
- **Почасовой перепрос статусов — `app:ingestion:orders:refresh-statuses`** (cron `47 * * * *`). Потоки заказов фильтруются по времени СОЗДАНИЯ, поэтому заказ попадает в них один раз и его дальнейшие смены статуса не увидел бы никто; единственное исключение — поток изменений WB statistics, но он сообщает только об отмене.
- Цикл работает **без `SyncJob` и без курсора**: продвигать здесь нечего — множество опрашиваемых заказов задаётся их собственным состоянием, а не окном времени. Задача синхронизации упиралась бы в `ActiveBackfillExistsException` на каждом втором часе. Параллельные прогоны отсекает `LockableTrait`.
- Порядок опроса планируется по отметке ПОПЫТКИ (`statusRefreshAttemptedAt`), а не наблюдения: ни разу не опрошенные первыми, затем по возрастанию. Попытка бывает без наблюдения — 404, ответ без поля статуса, отсутствие заказа в успешном ответе WB, — и по отметке наблюдения такие заказы стояли бы в начале очереди вечно, а остальные заказы кабинета не опрашивались бы никогда, попадая сразу в `STUCK_ORDER`.
- Ozon перечитывается по одному отправлению (`/v2/posting/fbo/get`, `/v3/posting/fbs/get`); 404 означает «Ozon такого отправления не знает» и не роняет прогон. Дополнительные блоки (`analytics_data`, `financial_data`) не запрашиваются: перепросу нужен только статус, а ответ целиком лежит в raw год. Схема выбирает эндпоинт исчерпывающим `match`: `UNKNOWN` спросить нечем, и «по умолчанию FBO» дало бы ложный 404 вместо честной ошибки. Ответ, нарушивший контракт, едет вместе с исключением и попадает в raw — кроме невалидного JSON, где разбирать нечего. Номер в ответе сверяется с запрошенным — иначе статус чужого отправления записался бы этому заказу незаметно. WB опрашивается пачками через `/api/v3/orders/status`, и только те заказы, у которых есть номер marketplace-api (`externalOrderId`): заказ, известный лишь из потока изменений, спросить не у кого — эндпоинта «статус по `srid`» не существует. Отсев идёт в SQL, ДО лимита: у таких заказов `statusObservedAt` навсегда NULL, то есть они вечно первые в очереди и иначе съедали бы лимит целиком.
- Сбой одного подключения не отменяет уже полученного: ответы, приехавшие до 429 или таймаута, применяются. Отказ авторизации считается отдельно от повторяемых сбоев — протухший ключ ждёт человека, поэтому даёт агрегированный `error` и ненулевой код возврата команды, тогда как 429 и таймаут остаются `warning`. Испорченный ответ ОДНОГО отправления подключение не роняет: иначе одно вечно кривое отправление каждый час останавливало бы обработку всех следующих заказов кабинета. Заказы чанка, на который ответа не пришло вовсе, не считаются «неизвестными маркетплейсу»: их просто не спросили.
- Наблюдения применяются в короткой транзакции с перечитыванием заказов под `PESSIMISTIC_WRITE` ОДНИМ запросом на пачку (`findManyForUpdate`, порядок по `id` — единый порядок захвата блокировок): между выборкой и записью проходят внешние HTTP-запросы, и загруженные сущности за это время устаревают. Блокировка берётся ПОСЛЕ сети — держать её во время опроса значило бы держать минутами. Время наблюдения снимается СРАЗУ после каждого ответа (у WB — после каждого чанка), а не один раз на подключение: подключение — это до тысячи последовательных запросов, и общая отметка приписала бы первому ответу время последнего, из-за чего устаревшее наблюдение выигрывало бы у свежего. Ту же блокировку берёт и нормализация (`findManyByExternalIdsIndexed(forUpdate: true)` внутри транзакции): односторонняя блокировка не защищает — writer, прочитавший строку раньше, всё равно перезаписал бы её отложенным UPDATE. Первой в этой транзакции блокируется сама запись сырья и перечитывается: две параллельные доставки одного сообщения иначе обе увидели бы статус не `DONE`, и вторая пошла бы разбирать как первый раз. Порядок блокировок один для всех нормализаторов: сырьё, затем заказы, обе выборки — по `id`. Тем же способом останавливаются зависшие заказы: кандидаты перечитываются под блокировкой и условие зависания перепроверяется, иначе конкурентная нормализация успела бы довести заказ до терминального статуса между выборкой и записью.
- Ответ маркетплейса кладётся в raw ради аудита под отдельным `resourceType` (`*_order_status_refresh`) с идентификатором прогона вместо `syncJobId`. Маппера у этого ресурса нет, и запись сразу помечается `skipped`: оставленная в очереди, она висела бы там вечно.
- Заказ, нетерминальный дольше окна опроса, перестаёт опрашиваться (`refreshStoppedAt`) и попадает в видимую очередь как `NormalizationIssueKind::STUCK_ORDER`. Проблема привязывается к сырью, из которого заказ наблюдался последний раз: у самой остановки своего payload нет, а разбирающему нужно с чего-то начать. Заказ без сырья (состояние недостижимое, но не проверяемое схемой) останавливается ТОЖЕ — просто без записи в очереди, и об этом кричит агрегированный `error`. Поиск зависших идёт ОТДЕЛЬНО от подключений и по всем компаниям (`findStuckAcrossCompanies`, `@companyScopeExempt`): зависание не зависит от того, живо ли ещё подключение, а отключённый кабинет иначе оставлял бы свои заказы вечно нетерминальными и невидимыми.
- Незнакомый токен статуса при перепросе даёт тот же `UNKNOWN_ORDER_STATUS`, что и при нормализации: одно доменное понятие — одно определение. Ответ, нарушающий контракт (отправление без поля статуса), считается отдельно от честного 404 и всё равно сохраняется в raw — именно он и нужен как доказательство.
- Устаревшее наблюдение фиксируется как факт, но переходом не считается: у события `applied = false` и пустой `previousStatus`. `NULL` в этой колонке — строки, записанные до её появления: восстановить признак для них нечем, и проставить `true` значило бы задним числом объявить переходами то, чего не было.
- События журнала различаются ПОРЯДКОВЫМ НОМЕРОМ внутри пары (сырьё, заказ), а не содержанием. Содержательного ключа, свободного от дефекта, не существует: одно сырьё может нести A → B → A → B, и любой набор колонок статуса подавит одно из повторяющихся наблюдений — заказ переход применит, а журнал его потеряет. От повторной записи защищает не индекс, а транзакция разбора и отдельный путь повтора (`reapply()`).
- Между подключениями карта идентичности очищается: иначе память растёт как ОБЩЕЕ число обработанных заказов, а не как лимит на подключение, и после OOM следующий прогон снова начинается с первых подключений — последние голодали бы постоянно.
- Неожиданный HTTP-код останавливает подключение, а нарушение формы успешного ответа — только одно отправление. Смешивать нельзя в обе стороны: сломанный эндпоинт дал бы сотни одинаковых запросов и успешный прогон, а одно кривое отправление каждый час останавливало бы обработку всех следующих.
- Учётные данные Ozon запоминаются на процесс (`CredentialFacadeOzonCredentialProvider`): перепрос ходит по одному отправлению, и чтение секрета из БД на каждый вызов было бы N+1 с повторной расшифровкой. Заменённый ключ подхватывается следующим процессом. Записанное иначе (`previousStatus = DELIVERED`, `status = SHIPPED`), оно утверждало бы движение заказа, которого не было.
- Промах тоже документируется: 404 Ozon и заказ, отсутствующий в успешном ответе WB, кладутся в raw синтетической строкой с `_ingestion_outcome`. Тела у промаха нет, но утверждение «спросили — не нашли» через месяц иначе нечем подтвердить.
- Очередь перепроса опирается на частичный индекс `idx_ingest_order_refresh_queue` (`Version20260902170000`): `LIMIT` ограничивает результат, но не число строк, которые PostgreSQL обязан отфильтровать и отсортировать на каждое подключение. Индекс включает выражение `CASE` из `ORDER BY` и исключает терминальные статусы — заказ, созданный сразу доставленным, имеет пустую отметку попытки и занимал бы начало индекса. Проверено `EXPLAIN (ANALYZE)` на 200 000 заказов (20 компаний, 40 подключений): индекс используется, при упорядоченном сканировании сортировки нет вовсе — 205 буферов и 1,1 мс против 4039 буферов и 10,7 мс у bitmap-плана с top-N сортировкой.
- `OrderStatusJournal` — единственное место, где статус наблюдается и попадает в журнал. Путей наблюдения два (разбор сырья и перепрос), инварианты у них общие, и две копии правил «когда писать событие» и «когда двигать статус» разошлись бы. Повтор уже разобранного сырья наблюдением не является и идёт через `reapply()`: состояние пересчитывается, событий не появляется. Иначе повтор вёл бы себя по-разному в зависимости от момента — сырьё, впервые разобранное при том же статусе, событий не давало, а после следующей смены статуса тот же повтор дописывал бы перевёрнутый переход с `previousStatus` из будущего.
- Порядок событий журнала при равном `observedAt` задаёт `recorded_seq` — номер, выданный счётчиком САМОГО ЗАКАЗА (`ingest_orders.status_event_seq`) под его блокировкой (`Version20260902200000`). Ни `raw_record_id`, ни `id` события для этого не годятся: сырьё получает идентификатор при загрузке, задолго до разбора и другим процессом, а UUID v7 упорядочен лишь по миллисекунде — два процесса, взявшие блокировку внутри одной миллисекунды, могли дать порядок, обратный порядку применения. Счётчик у заказа, а не глобальная последовательность: монотонность нужна в пределах одного заказа, а общая последовательность добавила бы точку соперничества между всеми компаниями.
- Неустранимый сбой подключения (`brokenConnections`) отделён от retryable: ответ, нарушающий контракт эндпоинта, через час будет ровно таким же. Он даёт `error` и НЕНУЛЕВОЙ код возврата команды — иначе постоянная несовместимость API под `--quiet` в кроне выглядела бы как успешный прогон при подключении, которое не обновляется вовсе. 429 и таймаут остаются `warning` и нулевым кодом: они лечатся следующим прогоном.
- `updatedAt` заказа НИКОГДА не едет назад (`max(current, writeTime)`): момент операции снимается до ожидания блокировки, а под ней перечитывается состояние, которое конкурент мог записать позже. Своё время остаётся в собственных колонках, а выборка «что изменилось с такого-то момента» не теряет чужую свежую запись. Время остановки зависших снимается ПОСЛЕ получения блокировок — ожидание может занять минуты.
- У снимка и частичного наблюдения есть ВЛАДЕЛЕЦ (`snapshot_raw_record_id`, `partial_raw_record_id`, `Version20260902210000`). При равном времени повтор СВОЕГО сырья принимается, чужого — нет: у уже разобранного сырья отметка оси равна его собственному `fetchedAt`, и полный запрет отобрал бы у `forceReplay` его смысл — маппер починили, а цена и состав остались бы прежними. Исторические заказы владельца НЕ получают: обратное заполнение из `last_raw_record_id` выглядело безопасным и таким не является — этот указатель двигается только принятым статусом, а снимок применяется и без статуса, поэтому заполнение назвало бы владельцем чужое сырьё и разрешило бы ему откатить чужие данные. Неизвестный владелец считается чужим, то есть исторические заказы сохраняют прежнее осторожное поведение.
- **Выкатка этих миграций требует ОСТАНОВКИ ingestion-воркеров, а не rolling deployment.** Уникальный индекс журнала переезжает с `(company, raw, order, raw_status)` на `(company, raw, order, occurrence)`, а воркер прежней версии `occurrence` не пишет вовсе: законная пара A → B из одного сырья получит у него два нуля и нарушит новый индекс. Разбор такого сырья откатится и уйдёт в повтор — данные не теряются, но пока старые воркеры живы, часть сообщений будет падать. Тот же старый воркер не берёт блокировок нового протокола и способен перезаписать состояние, только что записанное перепросом. Порядок: остановить (или дренировать) ingestion-воркеры → применить миграции → выкатить код → включить почасовой крон перепроса.
- Значение, записанное `datetime_immutable_us`, ЧИТАЕТСЯ прежним стандартным типом: `createFromFormat('Y-m-d H:i:s', …)` разбирает дробную часть как хвост и возвращает объект. Это про выкатку — rolling deployment не роняет normalize-worker'ы прежней версии на гидратации общей таблицы сырья. Проверено тестом, а не рассуждением.
- ПОВТОР уже разобранного сырья не принимает равное время НИ ПО ОДНОЙ оси — ни статусной, ни снимочной, ни частичной. Для наблюдения «последний победил» осознанное правило, для повтора — нет: он ничего нового не сообщает, а применённый заново откатывал бы цену, валюту, атрибуты и состав, записанные другим сырьём того же мгновения. Статусная ось была закрыта отдельно, и в этом была ловушка: заказ выглядел согласованным по статусу, а порча остальных данных ничем себя не выдавала.
- Объект, записанный до провалившегося `flush()` или коммита, НЕ удаляется — его путь уходит в `error`. Соблазн удалить синхронно был и оказался опасен: исход коммита бывает неопределённым — PostgreSQL мог зафиксировать строку, а клиент потерять подтверждение, — и удаление оставило бы живую запись без нагрузки и без отметки `payload_pruned_at`, то есть необратимую потерю вместо занятого места. Правило одно для `StoreRawBatchAction` и для аудита перепроса. Сирота при этом видима: retention ищет кандидатов среди строк и объекта без строки не найдёт никогда, поэтому убрать его может только человек по пути из лога, убедившись, что строки на него нет. Автоматический reconciler с доказательством отсутствия владельца без TOCTOU — FOLLOW-UP.
- Проблемы разбора записываются ПАЧКОЙ (`recordMany`) за ДВА запроса, а не за два на проблему: поштучный вызов брал бы блокировку сырья и читал отметки на каждую, а прогон заводит их до тысячи за раз и держит при этом блокировки всей пачки. Первый запрос отвечает, КОМУ принадлежит каждая строка, и делает это без блокировки; второй блокирует и читает отметки — в глобальном порядке по идентификатору. Авторизуется ПАРА «компания + строка», а не идентификатор: список идентификаторов позволял бы честной команде своей компании открыть дорогу поддельной команде того же идентификатора под чужой компанией. Порядок глобальный потому, что иначе пачка и прогон retention берут строки в разной последовательности и складываются в цикл; а фильтр по компании внутри блокирующего запроса этот порядок разрушил бы. Чужую строку нельзя блокировать даже на мгновение — это межтенантный побочный эффект, задерживающий чужой ingestion, и компания у строки неизменяема, поэтому предварительная проверка владения не устаревает. Размер пачки ограничен явно (1000, наибольший `--limit` прогона): блокировки живут до конца транзакции вызывающего, и неограниченная пачка остановила бы ingestion надолго.
- Токен статуса с NUL (`"deliver\u0000ed"` — валидный JSON) бракуется в обоих валидаторах, Ozon и WB, причём проверка стоит ДО `trim()`: стандартный `trim()` срезает `\0` по краям, и `\0delivered` превращался бы в допустимый `delivered` — повреждённый ответ принимался бы как настоящий терминальный статус. PostgreSQL не принимает `0x00` в text: такое значение проходило по типу, `trim()` и длине, доезжало до финального flush и откатывало общую транзакцию подключения вместе с уже собранными наблюдениями соседей. Сырьё сохраняется до разбора, доказательство остаётся.
- Ответ WB применяется только к заказу с ТЕМ ЖЕ номером маркетплейса, что спрашивали: номер фиксируется ДО сети для КАЖДОГО спрашиваемого заказа (отметка попытки ставится и при промахе, и при браке, и при сбое — все они о номере, который спрашивали) и сверяется под блокировкой с перечитанным заказом. Для Ozon так же фиксируется СХЕМА: по ней выбирали эндпоинт, и ответ старого пути не приписывается переклассифицированному заказу. Между запросом и записью проходят минуты, и параллельная нормализация может сменить `externalOrderId`; без сверки ответ для номера 5 ложился бы на заказ, который теперь связан с номером 7, в журнал попадал бы чужой переход, а терминальный результат навсегда закрывал бы перепрос. Несовпадение откладывает заказ целиком — без отметки попытки и без наблюдения: попытка была не о нём.
- Присвоение и применение номера маркетплейса СЕРИАЛИЗОВАНЫ транзакционным advisory-замком на подключение (`IngestOrderRepository::lockConnectionScope`, `pg_advisory_xact_lock(hashtext(company:source:connection))`). Нормализация берёт его первым — до сырья и заказов, перепрос — до блокировки заказов; порядок «advisory → сырьё → заказы» один для всех. Под ним перепрос ПЕРЕПРОВЕРЯЕТ коллизии непосредственно перед записью: проверка до сети устаревала за минуты запроса, и ответ на номер, присвоенный тем временем ещё одному заказу, ложился на первого носителя — вплоть до терминального статуса. Уникального ограничения на `external_order_id` нет намеренно: коллизии есть в данных, их видят и откладывают.
- Пакетная запись проблем логирует «подготовлено», а не «записано»: `wrapInTransaction()` изнутри чужой транзакции — лишь вложенный уровень, и утверждать «записано» вправе только тот, кто коммитит.
- Номер отправления Ozon проверяется ДО вызова клиента и обязан быть КАНОНИЧЕСКИМ — непустым и без пробелов по краям; иначе заказ считается `invalid`, получает отметку попытки и не прерывает прогон. Клиент номер НЕ нормализует: срезав пробелы, он спросил бы «P-1» вместо « P-1 » и сверил бы номер ответа уже с обрезанным — статус чужого отправления вернулся бы как ответ на наш заказ. Неканонический номер для клиента — ошибка вызывающего. Клиент на пустой номер бросает исключение, и без проверки один испорченный заказ обрывал всё: накопленные ответы не применялись, следующие подключения не обрабатывались, а сам заказ вечно стоял первым в очереди.
- Остановка зависших блокирует только СВОЁ сырьё: владелец выясняется до блокировки (`ownersOf`), а заказ, чей указатель ведёт на сырьё другой компании, останавливается как заказ без доказательства. Указатель — данные, они могут быть повреждены, и `PESSIMISTIC_WRITE` на чужую строку задерживал бы чужой ingestion.
- `substatus` Ozon при перепросе — УТОЧНЕНИЕ и в нормализацию не попадает; непригодное уточнение отбрасывается с `warning`, а статус применяется. Пока оно отклоняло весь ответ, валидный переход — в том числе терминальный — не попадал ни в заказ, ни в журнал, а отметка попытки сдвигалась: заказ доезжал до STUCK_ORDER из-за поля, которое на статус не влияет. Принятое наблюдение при этом ЗАМЕНЯЕТ уточнение, а не оставляет прежнее при пустом: `delivered` рядом с `posting_on_way_to_city` — противоречие, которого маркетплейс не присылал.
- Нормализация тоже пишет проблемы пачкой (`recordMany`, чанками по 1000) перед финальным flush, а не по одной внутри цикла: партия до 20 000 заказов давала бы десятки тысяч вложенных транзакций и запросов под блокировками сырья и всех заказов партии — пока часовой перепрос ждёт те же строки.
- Незнакомый токен статуса попадает в видимую очередь, когда наблюдение ЗАПИСАНО в журнал, а не когда оно сдвинуло состояние. Наблюдение, проигравшее более свежему, состояние не двигает, но событие пишет — и токен в нём такой же настоящий; пока условием было «изменилось», сломанный контракт API оставался только в журнале, а если победившее наблюдение сделало заказ терминальным, второй попытки не было бы никогда.
- Тело WB, которое не является JSON или объектом, — свойство ЭНДПОИНТА (`endpointWide`, ненулевой код возврата), а разобранный скаляр идёт в сырьё через конверт. Прежде полностью несовместимый ответ выглядел как успешный часовой прогон.
- Строка статуса со строковым номером (`"id": "5"`) ОПОЗНАЁТСЯ, хотя и бракуется: заказ она называет однозначно. Пока опознание требовало `int`, такой заказ считался и `invalid`, и `missing`, а в аудит уходило ложное «маркетплейс его не вернул».
- Зависший заказ, чей указатель на сырьё цел, а строки сырья нет, останавливается — не откладывается. Откладывание было вечным: строка не появится, а заказ старейший и при малом лимите занимал бы начало очереди зависших всегда. Отличается это от конкурентной смены указателя картой «заказ → сырьё на момент отбора».
- Ответ на запрос статусов WB разбирается СТРОГО к контейнеру и терпимо к строкам: `orders`, не являющийся списком, — свойство эндпоинта (`endpointWide`, ненулевой код возврата), а не-объектная строка внутри корректного списка отбраковывается поштучно. Прежде одна такая строка уносила все корректные наблюдения соседей, а поломка контейнера считалась дефектом пачки и заканчивалась успешным прогоном.
- Две строки одного номера бракуют ОБЕ: счётчик отбракованных строк учитывает и ту, что была принята до повтора.
- Верхняя граница номера маркетплейса — `PHP_INT_MAX`, а не число цифр: проверяется обратным преобразованием `(string) (int) $id === $id`. Предел в 18 цифр отвергал бы настоящий девятнадцатизначный номер навсегда, доводя заказ до STUCK_ORDER, а переполнение молча даёт `PHP_INT_MAX`.
- Доказательством считается любой РАЗОБРАННЫЙ ответ, а не только JSON-объект. `[]`, `"broken"` и `0` нарушают контракт ровно так же; не-объект заворачивается в конверт `_malformed_response`, потому что строка сырья — объект на запись. Пустое доказательство означало бы, что сырья не появится вовсе и разбирать дефект интеграции будет не по чему. `null` остаётся `null`: разбирать было нечего.
- Номер маркетплейса WB обязан быть КАНОНИЧЕСКИМ положительным десятичным числом, помещающимся в `PHP_INT_MAX`: `^[1-9]\d{0,18}$` И обязательная проверка обратным преобразованием `(string) (int) $id === $id`. Дальше строка становится ключом `int`, а поиск коллизий сравнивает строки: `5` и `05` дублями не считались, а ключ давали один — и один заказ молча затирал другой, оставаясь без наблюдения и без отметки попытки, то есть вечно первым в очереди. Граница именно `PHP_INT_MAX`, а не число цифр: предел в 18 цифр отвергал бы настоящий девятнадцатизначный номер навсегда, а переполнение молча даёт `PHP_INT_MAX` — обратное преобразование единственная точная проверка.
- Коллизия номеров ищется среди ВСЕХ заказов подключения, включая терминальные и остановленные. Один номер маркетплейса — один заказ маркетплейса; неоднозначность создаёт сам факт двух носителей, а не то, опрашиваем ли мы второго. Пока область совпадала с очередью, пара «нетерминальный + терминальный» давала `COUNT = 1`, и ответ единственного заказа маркетплейса приписывался, возможно, не тому.
- Две строки ОДНОГО заказа в ответе WB бракуют весь номер, а не лишнюю строку. Оставить первую значило бы выбрать статус по порядку в ответе: строки противоречат друг другу, и если произвольно выбранная окажется терминальной, заказ навсегда выпадет из перепроса.
- В сырьё уходят строки ОТВЕТА (`WbOrderStatusPage::$auditRows`), а не наш разбор. В `statuses` оси нормализованы, и запись, объявленная сырым ответом маркетплейса, содержала бы наши значения вместо чужих — отклонение вроде `" complete "` после такой записи уже не восстановить, а разбирают потом именно его.
- Блокировки берутся в одном порядке всюду: СНАЧАЛА сырьё, ПОТОМ заказы. Порядок задаёт нормализация — она иначе не может, разбор идёт от сырья. Часовая остановка зависших брала их наоборот, и две транзакции складывались в цикл: крон держал заказ и ждал сырьё, нормализатор держал сырьё и ждал заказ. PostgreSQL разрывает цикл, убивая одну из транзакций: пачка остановки откатывалась целиком, а часовой прогон падал. Заказ, у которого сырьё сменилось между выборкой и блокировкой, откладывается до следующего прогона.
- Зависший заказ БЕЗ сырья тоже останавливается — просто без записи в очереди на разбор, и об этом кричит `error`. Пока его пропускали, получалось обратное задуманному: окно опроса его уже не захватывало, а выборка зависших отсеивала, — заказ не обновлялся, не останавливался и никуда не попадал, а лимит остановки тратился на него впустую каждый прогон.
- **Ограничение текущего охвата:** Ozon фильтрует отправления по времени СОЗДАНИЯ, поэтому почасовой обход видит заказ один раз и его последующие смены статуса не заметит. Отслеживание статусов обеспечивает описанный выше цикл перепроса, а не этот коннектор.
- Продолжение пагинации несёт замороженное окно и смещение (`{"since","to","offset"}`), а персистентный курсор двигается только после того, как окно дочитано. Курсор вида `{"since"}` — обычное состояние, `{"since","to","offset"}` — незавершённое окно.
- **Тип `datetime_immutable_us` отвечает и за ЗОНУ.** Колонка без зоны хранит голые «стенные часы», поэтому момент приводится к зоне приложения на записи и разбирается в ней же на чтении. Раньше значение писалось в зоне ОБЪЕКТА: отметка из `ClockInterface` (UTC) ложилась в базу как UTC и читалась как местная — каждый round-trip терял смещение зоны. На заказах это делало наблюдение «старше самого себя», а в UI верификации показывало время скачивания сырья на три часа раньше, чем оно было.
- **Отметки наблюдения хранят микросекунды** (`datetime_immutable_us`, `Version20260902160000`). Колонки были `TIMESTAMP(6)` и раньше, но стандартный `datetime_immutable` форматирует значение как `Y-m-d H:i:s` независимо от точности колонки, и микросекунды терялись при записи. Два наблюдения внутри одной секунды становились неразличимы, а наблюдение принимается «не старше» текущего — поэтому `10:00:00.900`, сохранённое как `10:00:00`, проигрывало более СТАРОМУ `10:00:00.100`, обработанному позже: статус ехал назад, а в журнале появлялся перевёрнутый переход. Тип применён точечно — к четырём отметкам `ingest_orders`, `observed_at` журнала и `fetched_at` сырья (последнее и есть момент наблюдения для нормализации). Остальные 55 колонок времени в проекте не тронуты: это отдельное решение с отдельной проверкой совместимости.
- Таблицы заказов созданы **без FK** на `companies`/`marketplace_listings`: Ingestion ссылается на чужие сущности скалярами (см. правило `string $companyId` вместо `#[ManyToOne]`), и FK ввёл бы схемный дрейф относительно `doctrine:schema:update`.

- `OzonSellerReportMapper` and `OzonRealizationMapper` decompose one Ozon operation into multiple canonical transactions with a shared `operationGroupId`. External ids use `ozon:operation:{operation_id}:{component}` so multiple same-type Ozon components can coexist under the current `(companyId, source, externalId, type)` natural key.
- `NormalizeRawRecordAction` reads NDJSON raw payload, calls the mapper, upserts canonical transactions, records `NormalizationIssue` on mapper/control-sum problems, and marks the raw record `DONE`/`FAILED`. Normalization does not publish Finance events or write P&L aggregates.

### Ingestion: verification client API

- Client verification API lives under `/api/ingestion/verification/*` and is exposed through `App\Ingestion\Facade\IngestionFacade`.
- Endpoints:
  - `GET /api/ingestion/verification/coverage` — raw/canonical/open-issue coverage heatmap plus shop options.
  - `GET /api/ingestion/verification/reconciliation` — canonical transaction totals by shop vs latest legacy `OzonTransactionTotalsCheck` company-period control total.
  - `GET /api/ingestion/verification/issues` — unresolved normalization issues with human-readable descriptions only.
  - `GET /api/ingestion/verification/financial-summary` — monthly/category summary read directly from canonical `FinancialTransaction` rows.
- All controllers resolve `companyId` from `ActiveCompanyService`; DBAL read queries also include explicit `company_id` predicates and do not rely only on Doctrine filters.
- API period validation errors use `IngestionExceptionListener` and return `{ "error": { "code": "...", "message": "..." } }` with HTTP 422.
- Reconciliation reads `OzonTransactionTotalsCheck::getOzonTotals()["total_minor"]`; missing or invalid legacy totals are returned as `null`.
- Financial summary applies the requested `shop_ref` directly to canonical transactions and does not read or mutate Finance P&L tables.

### Ingestion: verification client UI

- Client verification pages are Twig + React islands under `/ingestion/verification/*`:
  - `GET /ingestion/verification/coverage` — coverage heatmap island.
  - `GET /ingestion/verification/reconciliation` — shop-scoped reconciliation island.
  - `GET /ingestion/verification/issues` — open normalization issues island.
  - `GET /ingestion/verification/financial-summary` — canonical financial summary island.
- Page controllers live in `App\Ingestion\Controller\Page`, require `ROLE_COMPANY_USER`, and only render Twig templates.
- React source lives in `site/assets/react/ingestion-verification/`; flat Vite entries live in `site/assets/react/ingestion-verification-*-page.tsx`.
- Data loading uses the existing `useAbortableQuery` + `httpJson` pattern and generated `site/assets/api/schema.d.ts` aliases. No TanStack Query dependency is added.
- `ShopSelector` persists the selected shop in `localStorage` key `ingestion.selected_shop`; reconciliation requires a concrete shop and does not call its API until one is selected.
- Coverage is also used as the current shop-options source because the backend verification API exposes shop options only through the coverage response.

### `OzonAccrualTypesAdminFacadeInterface` (`src/Ingestion/Facade/OzonAccrualTypesAdminFacade.php`)

Админский контракт справочника типов начислений Ozon; потребитель —
`Admin\Controller\IngestionExternalCategoriesController` (`ROLE_ADMIN`). Решения
глобальные — действуют для всех компаний; актор обязателен.

```php
// Очередь «Новые типы Ozon»: типы справочника с начислениями known = false и
// предложение (код, название, группа и её источник: отчёт Ozon / правило / нет).
typeQueue(int $limit = 100): list<App\Ingestion\Application\DTO\OzonAccrualTypeQueueItem>
// Спорные группы: отчёт кабинета подтвердил другую группу, чем действующая.
groupDisputes(): list<App\Ingestion\Application\DTO\OzonAccrualTypeDisputeView>
// Закрытый список групп Ozon для форм.
ozonGroups(): list<App\Ingestion\Application\DTO\CategoryGroupView>
// Маппинг по умолчанию неразобранным внешним категориям типа: код из справочника,
// название и группа админа, known = true, тип транзакции = текущий тип строк.
confirmType(int $typeId, string $groupCode, string $label, string $actorUserId): int
// Принять группу из спорного отчёта или оставить действующую.
resolveGroupDispute(int $typeId, string $expectedGroupCode, string $expectedDisputedGroupCode, bool $accept, string $actorUserId): void
// Импорт xlsx «Детализация начислений» (файл не сохраняется).
importDetailsReport(string $companyId, string $path, bool $dryRun, string $actorUserId): App\Ingestion\Application\DTO\OzonAccrualDetailsImportResult
```

### `OzonAccrualCategoryFacade` (`src/Ingestion/Facade/OzonAccrualCategoryFacade.php`)

> Marketplace этим фасадом больше не пользуется: с 11.09.2026 услуги by-day
> разбирает `OzonAccrualServiceCategoryResolver` по каталогу
> `Marketplace\Ozon\Domain\OzonCostCategory` — тому же, на котором построен маппинг
> затрат к категориям ОПиУ. Словари расходились, и затрата заводилась, но до
> отчёта не доходила. Фасад остаётся контрактом Ingestion для его собственных нужд.

```php
// Разобрать услугу Ozon из /v1/finance/accrual/by-day в категорию затрат.
// Read-only, без зависимостей: каталог категорий статический.
// Разрешает ТОЛЬКО по имени из справочника /v1/finance/accrual/types;
// номер type_id статью не выбирает (в каталоге `OzonAccrualCategory` карты
// type_id нет), алиасы сверены с `description` справочника Ozon.
// Неразобранная услуга возвращается с known = false и группой
// «Требует классификации» — видимая очередь на ручной разбор, не NULL и не «прочее».
resolveByServiceType(?string $typeId, ?string $typeName): App\Ingestion\Application\DTO\OzonAccrualCategoryView
```

### `IngestionFacade` (`src/Ingestion/Facade/IngestionFacade.php`)

```php
// Verification UI/API read models. Другого контракта у фасада нет: канонические
// транзакции наружу не отдаются — Ingestion не питает ими ОПиУ.
// @return array{cells: list<CoverageCellView>, shops: list<ShopOptionView>}
getCoverage(string $companyId, ?string $shopRef, DateTimeImmutable $from, DateTimeImmutable $to): array

// @return array{summary: ReconciliationSummaryView, byType: list<ReconciliationByTypeView>}
getReconciliation(string $companyId, ?string $shopRef, int $year, int $month): array

// @return array{items: list<IssueListItemView>, meta: PaginationMeta}
listIssues(string $companyId, ?string $shopRef, ?int $year, ?int $month, int $page, int $limit): array

// Строки загруженных отчётов Ozon Performance «Оплата за заказ» (`…:orders:…`, ресурс
// ozon_performance_search_promo_statistics) за дни [from, to]: по одной на (заказ, SKU, день), из
// последней версии; день, SKU заказанного и продвигаемого товара, расход. Только чтение. Читает
// MarketplaceAds (SyncOzonSearchPromoSpendAction) и сводная команда search-promo-orders-summary.
// $allSku — отчёт «все товары» (ALL_SKU_PROMO, `…:all-sku-orders:…`) вместо «выбранных» (SEARCH_PROMO).
getOzonSearchPromoOrders(string $companyId, DateTimeImmutable $from, DateTimeImmutable $to, bool $allSku = false): OzonSearchPromoOrders

// @return array{byMonth: list<FinancialSummaryMonthView>, byCategory: list<FinancialSummaryCategoryView>, marketplaceCategories: list<FinancialSummaryMarketplaceCategoryView>}
getFinancialSummary(string $companyId, ?string $shopRef, int $yearFrom, int $monthFrom, int $yearTo, int $monthTo): array
```

### `MarketplaceListingFacade` (`src/Ingestion/Facade/MarketplaceListingFacade.php`)

```php
findBySupplierSku(string $companyId, string $marketplace, string $supplierSku): ?string
findByMarketplaceSku(string $companyId, string $marketplace, string $marketplaceSku): ?string
findByBarcode(string $companyId, string $marketplace, string $barcode): ?string
```

## Модуль Inventory

### `InventorySnapshotSession` — поля

- `id` — UUID;
- `companyId` — string UUID;
- `source` — `MarketplaceType`;
- `status` — `SnapshotSessionStatus`;
- `triggerType` — `SnapshotTriggerType`;
- `triggeredBy` — UUID пользователя (для manual-trigger), nullable;
- `expectedPages` — ожидаемое число страниц, nullable;
- `receivedPages` — число сохранённых raw-страниц;
- `errorMessage` — текст ошибки для `partial/failed`;
- `correlationId` — UUID трассировки;
- `startedAt` — время старта загрузки;
- `finishedAt` — фактическое поле `completedAt`;
- `requestParams` на уровне session в текущей реализации отсутствует; технические параметры (включая `connectionId`) фиксируются в `InventoryRawSnapshot.requestParams`;
- `createdAt` / `updatedAt`.

Семантика:
- одна session = одна raw-загрузка;
- только `completed` session становится входом для async-normalization;
- `partial` / `failed` автоматически не нормализуются.

### `InventoryRawSnapshot` — поля

- `id`;
- `companyId`;
- `snapshotSessionId`;
- `source`;
- `sourceEndpoint`;
- `requestParams`;
- `responseStatus`;
- `responseBody`;
- `fetchedAt`;
- `fetchDurationMs`;
- `correlationId`;
- `pageNumber`;
- `isProcessed`;
- `processedAt`;
- `processingError`;
- `createdAt`.

Семантика:
- хранит raw-страницу ответа Ozon;
- raw JSON используется для диагностики и повторной нормализации;
- raw-слой не используется напрямую UI-отчётом остатков.

### `StockSnapshot` — поля

| Поле | Тип | Описание |
|---|---|---|
| `id` | `string` UUID | PK |
| `companyId` | `string` UUID | IDOR-ключ |
| `snapshotSessionId` | `string` UUID | Ссылка на InventorySnapshotSession |
| `snapshotDate` | `DateTimeImmutable/date` | День snapshot |
| `snapshotAt` | `DateTimeImmutable` | Точное время snapshot |
| `locationId` | `string` UUID | Ссылка на Inventory Location |
| `source` | `MarketplaceType` | Источник: сейчас Ozon |
| `sourceSku` | `string` | SKU источника, для Ozon = `stocks[].sku` |
| `sourceOfferId` | `?string` | Для Ozon = `item.offer_id` |
| `fulfillmentType` | `?string` | Для Ozon = `stocks[].type` (`fbo`, `fbs`, `rfbs`) |
| `listingId` | `?string` UUID | ID MarketplaceListing, если найден |
| `productId` | `?string` UUID | Product ID, если listing связан с товаром |
| `status` | `StockStatus` | Для этапа 1 всегда `Available` |
| `mappingStatus` | `StockSnapshotMappingStatus` | `mapped` / `unmapped` / `ambiguous` |
| `quantity` | `numeric(14,3)` | Для Ozon = `stocks[].present` |
| `reservedQuantity` | `numeric(14,3)` | Для Ozon = `stocks[].reserved` |
| `rawSnapshotId` | `string` UUID | Ссылка на raw page |
| `createdAt` | `DateTimeImmutable` | — |

Зафиксировано:
- `availableForSale` не хранится в БД;
- `availableForSale = quantity - reservedQuantity` считается в Query/UI;
- `reserved` не является отдельным `StockStatus`;
- `StockStatus::Reserved` не существует и не добавляется на этапе 1.

**Уникальность StockSnapshot (этап 1):**
- `company_id`
- `snapshot_date`
- `source`
- `source_sku`
- `fulfillment_type`
- `location_id`
- `status`

Почему так:
- `source_sku` обязателен в ключе, чтобы unmapped SKU за один день не конфликтовали;
- `listing_id` и `product_id` могут быть `null`, это ненадёжный ключ идемпотентности;
- upsert выполняется по day-level snapshot key.

### `Location` — Inventory

- используется как универсальная локация остатка;
- на этапе 1 для Ozon создаются агрегированные технические локации по fulfillment bucket:
  - `fbo`;
  - `fbs`;
  - `rfbs`;
  - `unknown` (если `fulfillmentType` отсутствует);
- это summary-location первого этапа, не детализация по складам Ozon;
- складская детализация — отдельный этап.

### `InventoryFacade` (`src/Inventory/Facade/InventoryFacade.php`)

```php
// Остатки на дату отчёта по листингам вместе с происхождением данных.
// Возвращает Application\DTO\StockOnDateResult, а не голую карту.
getStockQtyByListingOnReportDate(
    string $companyId,
    \DateTimeImmutable $reportDate,
    ?string $marketplace = null,          // 'ozon' | 'wildberries' | null — все источники
    ?FulfillmentScheme $scheme = null,    // Fbo | Fbs | null — обе схемы вместе
): StockOnDateResult
```

`StockOnDateResult` (`src/Inventory/Application/DTO/StockOnDateResult.php`):

| Поле | Тип | Смысл |
|---|---|---|
| `qtyByListingId` | `array<string, float>` | listingId → остаток, шт. **Отсутствие ключа = остаток неизвестен, а не ноль** |
| `snapshotDateBySource` | `array<string, string>` | marketplace → дата снапшота (`Y-m-d`), из которого взяты данные |
| `staleSources` | `array<string, string>` | marketplace → дата последнего снапшота, отброшенного как протухший |

Правило выбора snapshot: точное совпадение с датой отчёта → иначе последний с
`snapshot_date <= reportDate` → **но не старше порога свежести**; такой источник
попадает в `staleSources`, а его листинги в результат не входят. Остановившаяся
загрузка не должна выглядеть здоровыми данными.

Порог задаёт `Inventory\Domain\StockSnapshotFreshnessPolicy` (по умолчанию 2 дня) —
единственное определение понятия «снапшот протух». Его же использует гейт
`app:inventory:stock-freshness-check`, чтобы предикат не разошёлся между запросом
и мониторингом.

### Query — Inventory

#### `InventoryStockReportQuery`

- DBAL read-model для `GET /inventory/stocks`;
- обязательный IDOR-фильтр `company_id = :companyId`;
- ровно три фильтра: `source` (через `MarketplaceType`), `scheme` (`FulfillmentScheme`) и `snapshotDate`;
- схема вычисляется из `fulfillment_type` одним SQL-выражением:
  `CASE WHEN LOWER(TRIM(COALESCE(fulfillment_type, ''))) IN ('fbs', 'rfbs') THEN 'fbs' ELSE 'fbo' END`
  (`FulfillmentScheme::FBS_TYPES`); строка без типа — FBO. Каждая строка снимка попадает ровно в одну схему,
  поэтому сумма «Доступно расчётно» по FBO и FBS равна прежнему общему значению;
- `findEffectiveSnapshotDate(companyId, source, scheme, date): ?\DateTimeImmutable` —
  последний `snapshot_date <= :date` (`ORDER BY … DESC LIMIT 1` по индексу) **внутри схемы**, то есть семантика «остатки **на** дату»:
  в день без синхронизации (или без строк выбранной схемы) берётся ближайший предыдущий снимок.
  `null` — снимков на эту дату и раньше нет;
- `getPage(companyId, page, perPage, source, scheme, snapshotDate, breakdownColumns = [])` — выборка одного дня
  (`snapshot_date = :snapshotDate`); на день по источнику существует ровно один срез
  за счёт уникального ключа `uniq_inventory_stock_snapshot_day_item` и `upsertDaySnapshot()`;
- строка результата — **один `source_sku`** (`GROUP BY s.source_sku`): записи снимка по всем
  складам, типам и статусам суммируются, **кроме `in_supply`**. `quantity`, `reserved_quantity` и
  `available_for_sale = SUM(quantity - reserved_quantity)` — агрегаты без поставок, `in_supply` —
  отдельная сумма поставок Ozon в пути; `snapshot_at`, `source_offer_id`, `mapping_status` — `MAX()`
  внутри группы. `getTotals()` — то же, итог `StockReportTotals::$inSupply`; разбивка
  `getBreakdownColumns()` строки `in_supply` не учитывает. Колонка «В поставке» в отчёте — только при
  `inSupply > 0`;
- pagination через Pagerfanta; count-модификатор считает
  `COUNT(DISTINCT COALESCE(s.source_sku, ''))`, то есть страницы считаются по SKU,
  а не по записям снимка;
- `getBreakdownColumns(companyId, source, scheme, snapshotDate): array<string, array{value, label}>` —
  колонки разбивки «Доступно расчётно» по типам склада, ключ = алиас колонки в строке
  (`bd_<value>`). Набор строится по данным дня внутри схемы: у Ozon разбивка по `fulfillment_type`
  (в FBS — `FBS` / `RFBS`), у Wildberries разбивка идёт по `StockStatus` в порядке объявления enum;
- `getTotals(companyId, source, scheme, snapshotDate): StockReportTotals` — `SUM` тех же строк, что
  попадают в `getPage()` (без группировки по SKU): `quantity`, `reservedQuantity`, `availableForSale`
  numeric-строками. Шаблон показывает его как «Итого по фильтру» над таблицей; «Итого на странице»
  считается в Twig по строкам текущей страницы. Количества в UI — целые (`vf_number`, 0 знаков).
  Один тип внутри схемы — пустой массив: колонка дублировала бы «Доступно расчётно».
  Результат передаётся в `getPage()`, которая добавляет `SUM(...) FILTER (WHERE ...)` на каждую колонку;
- `getQuantitiesBySku(companyId, source, scheme, snapshotDate)` — `source_sku`, `MAX(listing_id)` и остаток
  без `in_supply` по каждому SKU всего фильтра (группировка как у `getPage()`); источник для оценки;
- `SELECT *` не используется; join с `inventory_locations` не нужен — склад в отчёте
  не выводится.

#### `StockReportValuator` (`src/Inventory/Application/StockReportValuator.php`)

- `value(companyId, source, scheme, snapshotDate): StockReportValuation` — колонки «Себест., ₽» и «Сумма, ₽»
  отчёта `/inventory/stocks`: себестоимость листинга на дату снимка через
  `MarketplaceFacade::getCostPricesForListingsOnDate()`, сумма = остаток (с резервом, без `in_supply`) ×
  себестоимость, округление до копейки по строке, итог — сумма округлённых строк;
- `StockReportValuation` — ключ `source_sku` (`''` без SKU), `costPrice()`, `value()`, `sumFor(skus)` для
  «Итого на странице», `totalValue` и `skusWithoutCost` (SKU с остатком без себестоимости) — для «Итого по фильтру»;
- только чтение, транзакций нет.

**Потребители:**
- `MarketplaceSalesController` (`GET /marketplace/sales`, route `marketplace_sales_index`) —
  оборачивает `QueryBuilder` в `Pagerfanta\Doctrine\DBAL\QueryAdapter`, per_page=50.
  Query-параметры: `marketplace`, `date_from`, `date_to`, `page`. Невалидные/массивные
  значения (`?marketplace[]=foo`, `?date_from=2026-04-31`) читаются через
  `query->all()` + локальные guard-helper'ы и трактуются как «фильтр не задан» —
  graceful-fallback вместо 400/500. Pagerfanta-навигация сохраняет активные
  фильтры через `routeParams` в include `partials/_pagerfanta.html.twig`.
- `SalesJsonExportController` (`GET /marketplace/sales/export.json`, route
  `marketplace_sales_export_json`) — `executeQuery()->fetchAllAssociative()` →
  `JsonResponse` с `Content-Disposition: attachment; filename="marketplace-sales-<Ymd-His>.json"`
  и encoding `JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES`.
  Payload: `{exported_at: ATOM, filters: {marketplace, date_from, date_to}, count, sales[]}`.
  Те же три фильтра, та же graceful-fallback-семантика. Endpoint **не** входит в
  публичный OpenAPI — потребляется из Twig обычным `<a href>`, `schema.d.ts` не
  затронут.

### `src/Inventory/Enum/SnapshotSessionStatus.php`

```php
enum SnapshotSessionStatus: string
{
    case Pending = 'pending';
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case Partial = 'partial';
    case Failed = 'failed';
}
```

### `src/Inventory/Enum/SnapshotTriggerType.php`

```php
enum SnapshotTriggerType: string
{
    case ScheduledNight = 'scheduled_night';
    case ScheduledDay = 'scheduled_day';
    case Manual = 'manual';
    case Retry = 'retry';
}
```

### `src/Inventory/Enum/StockStatus.php`

```php
enum StockStatus: string
{
    case Available = 'available';
    case InTransitToCustomer = 'in_transit_to_customer';
    case InTransitFromCustomer = 'in_transit_from_customer';
    case OnAcceptance = 'on_acceptance';
    case Defect = 'defect';
    case Blocked = 'blocked';
    case InSupply = 'in_supply'; // «В поставке»: активная заявка на поставку FBO Ozon, в остаток не входит

    public function label(): string; // «На складе», «В пути к клиенту», «В пути от клиента», …
}
```

Важно: `reserved` не является значением `StockStatus`.

### `src/Inventory/Enum/StockSnapshotMappingStatus.php`

```php
enum StockSnapshotMappingStatus: string
{
    case Mapped = 'mapped';
    case Unmapped = 'unmapped';
    case Ambiguous = 'ambiguous';

    public function label(): string; // «Сопоставлен» / «Не сопоставлен» / «Неоднозначно» — подпись бейджа в отчёте
}
```

Семантика:
- `unmapped` — по `sourceSku` не найден `MarketplaceListing`;
- `mapped` — найден ровно один `MarketplaceListing`;
- `ambiguous` — найдено больше одного `MarketplaceListing`, автоматически не выбираем.

### `src/Inventory/Enum/LocationType.php`

```php
enum LocationType: string
{
    case MpWarehouse = 'mp_warehouse';
    case MpAcceptance = 'mp_acceptance';
    case MpInTransitToCustomer = 'mp_in_transit_to_customer';
    case MpInTransitFromCustomer = 'mp_in_transit_from_customer';
    case SellerWarehouse = 'seller_warehouse'; // склад продавца (FBS)
}
```

### `src/Inventory/Enum/FulfillmentScheme.php`

```php
enum FulfillmentScheme: string
{
    case Fbo = 'fbo'; // товар на складе маркетплейса
    case Fbs = 'fbs'; // товар на складе продавца
    public const FBS_TYPES = ['fbs', 'rfbs'];
    public function label(): string;                                   // 'FBO' | 'FBS'
    public static function fromFulfillmentType(?string $type): self;   // FBS_TYPES → Fbs, остальное → Fbo
}
```
Переключатель отчёта `/inventory/stocks` (`?scheme=fbo|fbs`, по умолчанию `fbo`); смысл одинаков
для всех источников, отдельных положений под Ozon / WB / rFBS нет.

### Inventory routes

- `GET /inventory/snapshots` — список raw-загрузок;
- `POST /inventory/snapshots/request` — ручной запуск raw-загрузки Ozon;
- `POST /inventory/snapshots/request/wildberries` — ручной запуск raw-загрузки Wildberries;
- `GET /inventory/snapshots/{id}/json` — raw JSON по session;
- `GET /inventory/stocks` — UI-отчёт по нормализованным остаткам; фильтры `source`, `scheme` (FBO / FBS), `date`.

### Inventory — Ozon stock normalization

Первый этап Inventory для Ozon:

```text
SyncOzonInventorySnapshotMessage (async_sync)
↓
SyncOzonInventorySnapshotHandler
↓ Ozon Seller API POST /v4/product/info/stocks
InventoryRawSnapshot
↓ completed session
NormalizeInventorySnapshotMessage (async_pipeline)
↓
NormalizeInventorySnapshotHandler
↓
NormalizeInventorySnapshotAction
↓
OzonProductStocksRawNormalizer
↓
StockSnapshot
↓
GET /inventory/stocks
```

Семантика Ozon:
- `stocks[].sku` → `StockSnapshot.sourceSku`;
- `item.offer_id` → `StockSnapshot.sourceOfferId`;
- `stocks[].type` → `StockSnapshot.fulfillmentType`;
- `stocks[].present` → `StockSnapshot.quantity`;
- `stocks[].reserved` → `StockSnapshot.reservedQuantity`;
- `status = StockStatus::Available`;
- `source = MarketplaceType::OZON`;
- `availableForSale = quantity - reservedQuantity` считается в Query/UI.

Маппинг:
- `sourceSku` ищется в MarketplaceListing через MarketplaceFacade;
- 0 листингов → `StockSnapshotMappingStatus::Unmapped`;
- 1 листинг → `StockSnapshotMappingStatus::Mapped`;
- >1 листинга → `StockSnapshotMappingStatus::Ambiguous`;
- при orphan listing `productId = null`, но `mappingStatus = mapped`.

Ограничение этапа:
- не покрывает остатки по каждому складу Ozon;
- не покрывает товары в пути к клиенту;
- не покрывает возвраты от клиента;
- эти потоки добавляются отдельными загрузками/normalizer-ами.

#### Ozon — поставки в пути (`in_supply`)

Задача `docs/tasks/ozon-supplies-in-transit`. Источник — `ozon-fetcher`, а не Ozon: снимок
`ozon.supplies` (05:00) по каналу `GET /internal/snapshots/latest` (контракт
`services/_contracts/service-snapshot/v1`, токен `OZON_FETCHER_API_TOKEN`, адрес `OZON_FETCHER_BASE_URL`;
пустые — команда пропускает всё).

- `app:inventory:ozon-supplies-sync [--company-id]` (cron 05:50) → `SyncOzonSuppliesAction` по каждому
  активному seller-подключению Ozon (`connection_ref` = id подключения). Action коммитит сам: HTTP —
  до транзакции, запись дня — одна `wrapInTransaction()`.
- `OzonSupplyOrdersParser`: страницы списка, деталей и состава; состав без `bundle_id` идёт по одной
  поставке в порядке возрастания `bundle_id` до `has_next: false` — группы сопоставляются по этому
  порядку, расхождение числа групп и поставок — `UnexpectedValueException` (команда — ERROR, exit 1,
  ничего не пишет). Заявки `DATA_FILLING` (черновик) не учитываются.
- Строки: `status = in_supply`, `fulfillment_type = fbo`, `reserved_quantity = 0`, одна строка на
  SKU × склад назначения; локация `mp_acceptance`, `external_id = supply:<warehouse_id>` (без склада —
  `supply`, «Ozon — поставки»). Сопоставление с листингом — как у остатков Ozon (ровно один листинг).
- **Сессия.** Строки пишутся с `snapshot_session_id`/`snapshot_at` **последней сессии остатков
  (`available`) той же даты**: «последняя сессия дня» у `StockQtyByListingOnDateQuery` и
  `SessionsToRenormalizeQuery` не меняется, а фильтр `status = available` поставки не видит — остаток
  юнит-экономики и оборачиваемости прежний. Ответ сервиса сохраняется отдельной сессией
  (`InventoryRawSnapshot`, `source_endpoint` `ozon-fetcher …`), `raw_snapshot_id` строк — на неё.
- Повтор за день — замена окна: DELETE строк `in_supply` дня + INSERT. Снимок старше 2 дней, нет
  сессии остатков за дату снимка, 404 или 5xx/сеть сервиса — WARNING и пропуск кабинета; 401/403/422
  и ответ вне контракта — ERROR, exit 1.
- `in_supply` исключён из гейта непривязанных остатков (`UnmappedStockVariantsQuery`), подсчёта
  непривязанных строк `SessionsToRenormalizeQuery` и выбора последней сессии
  `StockQtyByListingOnDateQuery`.

### Inventory — Wildberries FBW stock normalization

Orchestration: ночной cron `app:inventory:wb-daily-sync` (04:15 MSK) и ручной запуск
через `POST /inventory/snapshots/request/wildberries`. Обе точки входят в один Action.

```text
RequestWbInventorySnapshotAction
↓ SyncWbInventorySnapshotMessage (async_sync)
SyncWbInventorySnapshotHandler
↓ обязательный refreshWbListingCatalog()
WB Product Cards list + trash → MarketplaceListing.marketplaceVariantId/isActive
↓ POST /api/analytics/v1/stocks-report/wb-warehouses, limit/offset
InventoryRawSnapshot
↓ completed session
NormalizeInventorySnapshotMessage (async_pipeline)
↓
NormalizeInventorySnapshotAction → StockSnapshot
```

429, transport и 5xx до первой raw-страницы завершают сессию как `failed`,
после сохранённых страниц — как `partial`; такие сессии не нормализуются.
`failed`/`partial` терминальны, поэтому следующий ночной прогон заводит новую сессию.
Сессия, застрявшая в `pending`/`in_progress` (например, при смерти воркера посреди
выгрузки), наоборот блокирует все последующие: `findLatestActiveByCompanyAndSource()`
не ограничен возрастом. Ручной сброс такой сессии — единственный выход; то же
поведение у Ozon.
Подключение должно использовать токен с доступом к Content API и Analytics API.
Активные Product Cards сохраняются с `MarketplaceListing.isActive = true`, карточки
из `/content/v2/get/cards/trash` — с `isActive = false`. Оба набора участвуют в
точном маппинге остатков по `chrtId`; отсутствие карточки в обоих ответах само по
себе не деактивирует существующий листинг.

Нормализатор WB принимает raw-страницы ответа
`POST /api/analytics/v1/stocks-report/wb-warehouses` и агрегирует строки по
`chrtId + warehouseId`, не смешивая размеры одной карточки. Существующая схема
`StockSnapshot` используется без дополнительной миграции.

Семантика WB:
- `chrtId` → `StockSnapshot.sourceSku` и точный маппинг листинга через `MarketplaceFacade::findListingsByMarketplaceVariantIds()`;
- `nmId` → `StockSnapshot.sourceOfferId` для трассировки родительской карточки;
- `warehouseId` → `Location.externalId`, `warehouseName` → `Location.name`;
- WB является источником правды для своих складов: при нормализации обновляются `Location.code`, `name`, `metadata` и `isActive`;
- `quantity` → `StockStatus::Available`;
- `inWayToClient` → `StockStatus::InTransitToCustomer`;
- `inWayFromClient` → `StockStatus::InTransitFromCustomer`;
- для всех трёх строк `fulfillmentType = fbw`, `reservedQuantity = 0`;
- все страницы одной сессии используют единый `snapshotAt = session.startedAt`.

`StockQtyByListingOnDateQuery` выбирает последнюю целую snapshot-сессию отдельно
для каждого marketplace source, содержащую хотя бы один замапленный листинг,
и суммирует только `StockStatus::Available` по всем типам склада — у Ozon это `fbo` + `fbs`,
у WB с ноября 2026 `fbw` + `fbs` (склад продавца). Параметр `$scheme` (`FulfillmentScheme`)
оставляет только одну схему тем же CASE-выражением, что в `InventoryStockReportQuery`;
фильтр применяется к строкам выбранной сессии, а не к выбору сессии — день без FBS-строк
не «откатывается» на старую сессию, а даёт пустой `qtyByListingId` при заполненном
`snapshotDateBySource`.
Товары в пути в количественный остаток `InventoryFacade` не входят.

#### Wildberries FBS — остатки склада продавца

Та же сессия и тот же обработчик: после последней FBW-страницы `SyncWbInventorySnapshotHandler`
выполняет фазу FBS (`fetchSellerStockPages`):

```text
MarketplaceFacade::getListingBarcodes(companyId, 'wildberries')   — пусто → фаза пропускается (info)
↓ GET https://marketplace-api.wildberries.ru/api/v3/warehouses      — склады продавца
↓ POST /api/v3/stocks/{warehouseId} {"skus": [баркоды]} порциями по WbInventoryClient::SELLER_STOCKS_CHUNK (1000)
InventoryRawSnapshot: sourceEndpoint = '/api/v3/stocks/<id>', requestParams.warehouseId / warehouseName / chunk,
                      pageNumber продолжает нумерацию FBW-страниц
```

- Токен должен иметь категорию «Маркетплейс». 401/403/429/5xx/transport в FBS-фазе — `warning`
  `WB seller warehouse stocks skipped.`, сессия всё равно `completed` с данными FBW; повтора внутри
  сессии нет, следующая ночь — новая попытка. Страницы FBS-фазы сохраняются **только все вместе**
  одним `flush()` после успеха всех складов и порций: частичный набор складов продавца выглядел бы
  полным остатком дня, и отчёт в режиме FBS показал бы его вместо предыдущего полного дня.
- Баркоды передаются в WB строками (`array_map(strval(...), array_keys(...))`): числовой баркод PHP
  делает int-ключом массива.
- `fetchSellerWarehouseStocks()` принимает только ответ со списком `stocks` из объектов с `sku`; HTTP 200
  другой формы — `WbInventoryApiException`, и фаза отбрасывается целиком (иначе страница сохранилась бы,
  нормализатор её пропустил бы, и неполный набор складов выглядел бы полным).
- Повторная доставка: FBW-страницы и FBS-страницы различаются по `sourceEndpoint`; при наличии хотя бы
  одной FBS-страницы фаза не повторяется.
- Нормализатор `WbSellerWarehouseStocksRawNormalizer` берёт только страницы с префиксом `/api/v3/stocks/`:
  `sku` (баркод) → `sourceSku`, `amount` → `StockStatus::Available` (отрицательное → 0),
  `fulfillmentType = fbs`, `reservedQuantity = 0`; локация `LocationType::SellerWarehouse`,
  `externalId = seller:<warehouseId>`, `code = WB-FBS-<warehouseId>`, `name` — имя склада.
- `sourceSku` — баркод, а не `chrtId`: у одного размера бывает несколько баркодов, и `chrtId`
  в уникальном ключе снимка схлопнул бы их. Листинг и `sourceOfferId` (nmId) подставляет
  `NormalizeInventorySnapshotAction` по карте `getListingBarcodes()`; баркоды берутся из каталога,
  поэтому строки по построению `mapped`.

### Messenger routing — Inventory

- `App\Inventory\Message\SyncOzonInventorySnapshotMessage` → `async_sync`;
- `App\Inventory\Message\SyncWbInventorySnapshotMessage` → `async_sync`;
- `App\Inventory\Message\NormalizeInventorySnapshotMessage` → `async_pipeline`.

Объяснение:
- `SyncOzonInventorySnapshotMessage` выполняет внешний HTTP-запрос к Ozon;
- `SyncWbInventorySnapshotMessage` обновляет WB Product Cards и загружает raw-остатки;
- `NormalizeInventorySnapshotMessage` выполняет локальную DB-heavy обработку raw JSON.

## Модуль Marketplace

### Marketplace: WB financial report sync status (дневной статус)

- Entity: `MarketplaceFinancialReportSyncStatus`.
- `companyId`: `string UUID` (неизменяемое поле, не часть бизнес-ключа).
- `connectionId`: `string UUID`.
- `businessDate`: `date` (`DateTimeImmutable`, `date_immutable` в ORM).
- Бизнес-ключ (idempotency / unique key): `connection_id + report_type + business_date`.
- `empty day` (статус `EMPTY`) **не равен** `missing day`: пустой день считается обработанным, а не пропущенным.
- `apiEndpoint` — техническое мета-поле источника/маршрута API, **не часть бизнес-ключа** статуса.

### Marketplace: append-only история ошибок WB financial sync

- Entity: `MarketplaceFinancialReportSyncError`.
- Назначение: хранит отдельные записи ошибок синхронизации как append-only историю; retry не перезаписывает предыдущую диагностику.
- Поля: `syncStatusId`, `companyId`, `connectionId`, `businessDate`, `errorClass`, `errorMessage`, `statusCode`, `responseExcerpt`, `requestPayload`, `createdAt`.
- `requestPayload` хранится в JSON-формате и **не должен** содержать API token, plaintext secret или полный raw response body.

### Marketplace: раскладка по провайдерам

Код конкретного маркетплейса живёт в каталоге провайдера, общий — в слоях модуля:

- `src/Marketplace/Wildberries/` (с 23.09.2026) — `Application/{Action,Processor,FinancialReport,Service}`,
  `Command`, `Controller(/Api)`, `CostCalculator`, `Domain`, `Exception`,
  `Infrastructure/{Api,Normalizer,Query,Redis}`, `MessageHandler`.
  Маршруты — ресурс `marketplace_wildberries_controllers` в `config/routes.yaml`.
- `src/Marketplace/Ozon/` (с 23.09.2026) — `Application/{Action,DTO,Processor,Reconciliation,Service}`,
  `Command`, `Controller`, `Domain`, `Exception`, `Infrastructure/{Api,Normalizer,Query}`,
  `MessageHandler`. Маршруты — ресурс `marketplace_ozon_controllers`.
- Общее: `Entity`, `Repository`, `Enum`, `Facade`, `Message`, контрактные DTO фасадов
  (`Application/DTO`, например `OzonTotalsCheckDTO`), файлы с ветками для обоих провайдеров (`MarketplaceController`, `MarketplaceFacade`,
  `ProcessMarketplaceRawDocumentAction`).

Правила:
- `Message/*` провайдера не переносится: FQCN лежит в сериализованных сообщениях
  очередей (`SyncWbFinancialReportDayMessage` остаётся в `App\Marketplace\Message`).
- Контракт фасадов — в общих `Facade` и `Application/DTO`: пространства
  `App\Marketplace\{Ozon,Wildberries}` закрыты для чужих модулей целиком
  (`ModuleBoundaryRules::test_marketplace_provider_code_is_closed_to_other_modules`),
  а провайдеры не зависят друг от друга (`…providers_do_not_depend_on_each_other`).

### Marketplace: загрузка начислений Ozon (by-day)

Единственный источник финансовых данных Ozon — `/v1/finance/accrual/by-day`
(`SyncOzonAccrualByDayMessage` → `SyncOzonAccrualByDayHandler`, транспорт
`async_sync`). Задачи ставит только `Ozon/Application/Service/OzonAccrualSyncPlanner::planRange(companyId, connectionId, from, to)`:
одно сообщение на бизнес-день (Europe/Moscow), от новых к старым; конец окна
ограничен вчерашним днём, начало поднимается до `EARLIEST_SAFE_DAY = 2026-09-08`
(дни раньше покрыты документами v3, повторная нормализация дала бы двойной учёт).
Потребители: cron `app:marketplace:ozon-financial-reports:sync` (отвергает окно
за порогом, а не обрезает), ручная синхронизация `SyncConnectionAction`
(Ozon SELLER; результат — `Application/DTO/SyncConnectionResult`) и первичный
синк нового подключения `TriggerInitialSyncHandler`.

Легаси v3 (`/v3/finance/transaction/list`, снят Ozon 09.09.2026) удалён
23.09.2026 (`docs/tasks/marketplace-ozon-v3-removal/`): `OzonDailySyncCommand`,
`OzonMonthRawRefreshCommand`, `SyncOzonReportMessage`, `InitialSyncMessage`,
`OzonAdapter` и реестр адаптеров. Формат `MarketplaceRawFormat::OZON_TRANSACTION_LIST_V3`
и его процессоры остаются: 967 документов переобрабатываются по сохранённому сырью.

### Marketplace: сверка с Ozon

Вкладка «Сверка Ozon» отвечает на вопрос «можно ли доверять данным». Две проверки (`OzonReconciliationCheck`):
`REALIZATION_VS_RAW` — «Реализация» против сырого by-day в базе `sale_price` (продажи и возвраты);
`RAW_VS_LEDGER` — сырой by-day против учёта: продажи/возвраты в базе `sale_amount` и затраты по категориям.
Напрямую «Реализация» и учёт не сравниваются: `marketplace_sales`/`marketplace_returns` хранят цену продавца
(`sale_amount`), «Реализация» — цену покупателя (`sale_price`). Комиссии в `marketplace_ozon_realizations` нет,
поэтому у блоков затрат только вторая проверка.

- Блок (`OzonReconciliationBlock`) выводит `Ozon/Domain/Reconciliation/OzonReconciliationBlockMap` из `OzonCostCategory::$xlsxGroup`;
  код вне `OzonCostCategory::recognizedCodes()` — блок `UNRECOGNIZED`. Отдельного справочника нет.
- Допуск (`OzonReconciliationTolerance`, 1 ₽): знаковая разница «цель − источник»; 0 — `MATCHED`, до 1.00 — `WITHIN_TOLERANCE`,
  больше — `MISMATCH`, нет данных у стороны — `NO_DATA`. Пустой набор статусов даёт `NO_DATA`, а не «сошлось».
- `OzonReconciliationRun` — один актуальный снимок на (компания, период); `OzonReconciliationLine` — проверка × блок × категория
  (пустой код — итог блока). Суммы — `bigint` в минорных единицах, валюта на Run; арифметика через `Money`. Истории прогонов нет.
- Затраты, чей `raw_document_id` не указывает на by-day документ (легаси v3), в сверку не входят; сумма пишется в `outside_raw_costs_minor`.
- Источники (`Ozon/Infrastructure/Query/Reconciliation/`, DBAL, только чтение, DTO в `Ozon/Application/Reconciliation/DTO/`):
  `OzonRealizationTotalsQuery` (нет строк → `null`, т.е. «нет данных»), `OzonRawAccrualTotalsQuery` (разворачивает JSON документа by-day
  через jsonb и пересчитывает продажи/возвраты в двух базах и затраты по категориям независимо от процессоров; не-массивы и нечисловые
  суммы пропускает), `OzonLedgerTotalsQuery` (учёт; только строки с `raw_document_id` на by-day документ). Нетто-расход = затраты − сторно.
  Сырьё и учёт читают только документы by-day с `processing_status = completed` (необработанный день — неполное покрытие, а не расхождение); «Реализация» — только
  документы с `records_created > 0` (счётчик пишется в финале первичной обработки, строки вставляются пакетами без общей транзакции, частичный отчёт нельзя принимать за полный).
  Суммы сырья округляются построчно до копеек, как делают процессоры.
- «Реализация» ↔ сырьё сравнимы только для месяцев, начатых не раньше `OzonAccrualSyncPlanner::EARLIEST_SAFE_DAY` (08.09.2026): by-day не заводит дни раньше, а «Реализация» — за весь месяц. Для сентября 2026 эта проверка — `NO_DATA` с пояснением (`OzonRawCoverage::coversWholeMonth`), а не расхождение; сверка «сырьё ↔ учёт» работает как обычно.
- Правила статуса строки: знаковая разница в допуске 1 ₽ **и** равное число записей (равные суммы при разном числе записей — `MISMATCH`: потерянные списание и сторно дают нулевое нетто);
  итог блока красный, если красна любая его категория (взаимно компенсирующие ошибки категорий не прячутся); `mismatch_count` снимка считает листья (категории и итоги блоков без категорий).
- `RunOzonReconciliationAction` (`Ozon/Application/Action/`) — сверка за календарный месяц: три Query → чистый `OzonReconciliationCalculator`
  (без БД) → снимок в одной транзакции (upsert Run, строки пересоздаются). Нет «Реализации» или сырья — `NO_DATA` с пояснением в `note`;
  неполная загрузка дней by-day (`OzonRawCoverage`: от `EARLIEST_SAFE_DAY` до вчера по Москве) не даёт общий статус лучше `NO_DATA`;
  общий статус — худший из итоговых строк блоков с данными. Ручной запуск: `app:marketplace:ozon-reconciliation:run --company-id --month=YYYY-MM`.
- HTTP (`Ozon/Controller/`): `GET /marketplace/ozon-reconciliation?month=YYYY-MM` (сводка из снимка, `MARKETPLACE_READ`, невалидный месяц → текущий по Москве),
  `POST /marketplace/ozon-reconciliation/run` (пересчёт синхронно, CSRF `marketplace_ozon_reconciliation_run`, `MARKETPLACE_WRITE`),
  `GET /marketplace/ozon-reconciliation/operations?month&kind=sales|returns|costs&block&category&page&limit` (drill-down по записям учёта из документов by-day,
  Pagerfanta, `limit` ≤ 200, любая ошибка параметров или страница вне диапазона → 422). Модель страницы строит `OzonReconciliationViewFactory` из Run и его строк.
- Гейт: `app:marketplace:ozon-reconciliation:check` (cron 07:10) пересчитывает снимки за текущий и прошлый месяц (МСК) у компаний с активным Ozon seller-подключением.
  Красное (exit 1 + один агрегированный `error`): расхождение «сырьё ↔ учёт» в итоговых строках блоков или сбой сверки компании; расхождение «Реализация ↔ сырьё» — `warning`;
  `NO_DATA` красным не бывает. `--report-only` — без падения и без `error`. В лог не попадают суммы.

### Marketplace: автозагрузка и автообработка «Реализации» Ozon

Отчёт «Реализация» (номер отчёта → заказ → CSV: `/v1/report/finance/realization/list`, `…/number/create`, `/v1/report/info`; Ozon обещает его до 5-го числа следующего месяца) приходит без ручных шагов. `OzonRealizationCsvParser` приводит CSV к форме прежнего `/v2/finance/realization`, её читают обработка и сверка.
- **Расписание.** Cron каждый час (`:17`) запускает `app:marketplace:ozon-realization-poll`. Окно задаёт `OzonRealizationPollWindow` (МСК): с 18:00 1-го числа до конца 8-го, отчётный месяц — предыдущий; вне окна команда выходит сразу.
  Старая единственная попытка `0 6 5 * *` убрана; ручная загрузка — `app:marketplace:ozon-realization-sync`.
- **Состояние** пары «компания × месяц» — `marketplace_financial_report_sync_statuses` (`report_type = ozon_realization`, `business_date` = первый день месяца, режим `poll`): миграции нет.
  Команда пропускает терминальные статусы (`success`, `auth_failed`, `failed_final`, `conflict`) и пары, чей `next_retry_at` не наступил; залипшие `raw_loaded/processing` (> 1 ч) получают повторную постановку именно обработки.
- **Загрузка** (`SyncOzonRealizationHandler`, `async_sync`): исход фиксируется в статусе, а не пробрасывается в Messenger (повторы ведёт опрос). Пустой ответ или 4xx → `empty` + повтор через час; 429 → `failed` по Retry-After; 5xx/сеть → через 30 мин; 401/403 → `auth_failed`;
  строки → документ `realization` сохраняется/перезаписывается, `raw_loaded` + хеш строк. `OzonRealizationFetcher` бросает типизированные исключения (`MarketplaceRateLimit/Auth/BadRequest/TemporaryApiException`); не один отчёт за полный месяц или чужой CSV — `MarketplaceInvalidApiResponseException` → `failed` и `error`, месяц не меняется.
- **Обработка** (`ProcessOzonRealizationMessage` → `async_pipeline`, `ProcessOzonRealizationHandler`): тот же `ProcessOzonRealizationAction`, что и «Применить выручку»; затем пересчёт сверки за месяц. Тот же отчёт повторно не обрабатывается (хеш),
  окончательно закрытый этап «Продажи и возвраты» → `conflict` + warning (предварительное закрытие не блокирует), сбой → `failed` + повтор через час и `error`.
- **Общая транзакционная защита реализации.** `ProcessOzonRealizationAction` берёт `MonthCloseAdvisoryLockQuery` до проверки существующих строк, затем блокирует и перечитывает raw-документ. Первичная обработка и DELETE/пересоздание атомарны, в том числе после батчевых `flush/clear`. Тот же lock используют закрытие и переоткрытие месяца; разные компании/месяцы независимы. Прямые вызовы UI/CLI защищены наравне с Handler. Финально закрытый этап и `financeLockBefore` запрещают обработку; для ремонта требуется явное переоткрытие. Непустой отчёт без совпадающего заголовка полного месяца отклоняется.
- **Сверка** считает «Реализацию» из сырого документа (`OzonRealizationTotalsQuery`), не из обработанной таблицы; на вкладке «Сверка Ozon» состояние отчёта показывает `OzonRealizationStateFactory`.
- **Гейт** `app:marketplace:ozon-realization-check` (cron 07:20, активен с 9-го по 16-е число): отчёт получен и применён (статус `success` либо строки в `marketplace_ozon_realizations`); иначе один агрегированный `error`, `conflict` — warning.
- **Догоняющий проход** `app:marketplace:ozon-realization-catchup` (cron 05:30): документы последних N (по умолчанию 3) закрытых месяцев (`OzonRealizationCatchupWindow`), загруженные, но не применённые
  (`records_created = 0`, пара не `success/conflict/failed_final/auth_failed`, `failed` с наступившим сроком, «залипшие» в работе дольше часа; нужно активное seller-подключение), получают `ProcessOzonRealizationMessage`
  (`OzonUnappliedRealizationQuery`; ≤ `--limit` за прогон, новые месяцы первыми). Закрытый этап → `conflict` в обработчике; старше окна — по слову Владельца. Гейт `app:marketplace:ozon-realization-unapplied-check` (cron 07:25, read-only):
  то же для документов, загруженных больше суток назад; один агрегированный `error`, `conflict` не краснит.

Одноразовая команда `app:marketplace:ozon-realization:repair-october-b57d7682`
восстанавливает только сохранённую реализацию октября 2026 целевой компании.
Без `--execute` только читает; для execute обязателен `--expected-raw-hash`
из согласованного dry-run. Проверяет точное удвоение мультимножества raw,
переоткрывает/восстанавливает/финально закрывает `sales_returns` одной
транзакцией под общим lock. Деньги и аналитики вне двух статей с СПП
сохраняются; регистр проверяется через `FinanceFacade::isPLRegisterConsistent()`.
Production запуск и изменение wrapper требуют отдельных named approvals.
Порядок: `docs/tasks/ozon-realization-duplicate-repair/production-runbook.md`.

### Marketplace: ключ записи продаж и возвратов Ozon by-day

Ключ `external_order_id` / `external_return_id` строится как «отправление + индекс товара» (`ozon-accrual-{ref}-product-{i}`, для возвратов `…-return-product-{i}`) и не содержит `accrual_id`; по нему возврат находит исходную продажу.
`OzonAccrualRecordKey::decide` различает начисления одного отправления и товара по `accrual_id`: свободный базовый ключ — запись под ним с меткой `raw_data._accrual_id`; то же начисление (тот же `accrual_id`, любая дата) — пропуск;
занят записью с меткой ДРУГОГО начисления, в том числе другого дня (переоформление Ozon: сторно + новое начисление) — запись под ключом `…-acc{accrual_id}`; занят исторической записью БЕЗ метки в тот же день — при равной сумме запись принадлежит этому начислению и ей проставляется метка (`claimLegacyRecord`: только метаданные, суммы/даты/привязки не меняются,
закрытые периоды не затрагиваются), при другой сумме, а также если запись другого дня, — запись под ключом `…-acc{accrual_id}`.
Метки (начисление, дата, сумма) читает `MarketplaceSaleRepository::getAccrualStamps` / `MarketplaceReturnRepository::getAccrualStamps` (по списку ключей, с `companyId`). Решение и открытые вопросы — `docs/tasks/marketplace-ozon-sale-key/TASK.md`.

### Marketplace: загрузка каталога товаров Ozon

Pipeline: `app:marketplace:ozon-listing-catalog:sync` (cron `40 3 * * *`, либо
`--company=<uuid>` вручную) → `SyncOzonListingCatalogMessage` (`async_sync`) →
`SyncOzonListingCatalogHandler` → `RefreshOzonListingCatalogAction`.

- `OzonProductCatalogClient` обходит `/v3/product/list` по `last_id` (limit 1000),
  затем `/v3/product/info/list` чанками по 1000 `product_id`. Первый эндпоинт —
  единственный источник, видящий товары **без продаж**: вход в него не зависит
  от содержимого нашей БД.
- Сырые ответы обоих эндпоинтов уходят в S3 через `RawStorageFacade::storeAndGetIds`,
  ресурсы `ozon_seller_product_list` и `ozon_seller_product_info`,
  `IngestSource::OZON`, `externalId` = `page-N` / `chunk-N`.
- **Ключ сопоставления — всё множество `sources[].sku`, а не верхнеуровневый `sku`.**
  У товара Ozon может быть несколько источников (sds/fbs), у каждого свой sku;
  на реальной выгрузке 50 товаров дали 78 SKU. Листинг, заведённый финансовым
  документом по FBS-схеме, находится только по вторичному sku. Обновляются **все**
  листинги товара.
- Товар, ни один SKU которого не имеет листинга, создаёт **одну** строку по
  верхнеуровневому `sku`. Вторая появится сама при первой продаже по второй схеме.
- `OzonListingCatalogUpsertQuery` — `ON CONFLICT ... DO UPDATE` по `name`,
  `supplier_sku`, `marketplace_created_at`, `last_seen_at`, `marketplace_data`.
  Финансовый `OzonListingUpsertQuery` остаётся `ON CONFLICT DO NOTHING`: общий
  `DO UPDATE` позволил бы финансовому документу перезаписывать каталожное имя.
- Каталог не меняет `is_active` и не пишет колонку `price`. Каталожная цена
  витринная, а не цена продажи, и лежит в `marketplace_data` вместе со статусом,
  признаком архива, картинкой и категорией. `marketplace_data` перезаписывается
  целиком: каталог — единственный писатель этой колонки.
- Глобальной транзакции на прогон нет: upsert идемпотентен, частичное применение
  дозаполняется следующим прогоном, а транзакция на весь каталог держала бы
  блокировки на `marketplace_listings` и мешала бы финансовому pipeline.
- Ручной запуск — `POST /marketplace/listings/sync-ozon-catalog`
  (`SyncOzonListingCatalogController`, CSRF, `ModuleAccess::MARKETPLACE_WRITE`,
  компания из `getActiveCompany()`). Диспатчит по одному сообщению на каждое
  активное Ozon SELLER-подключение компании.
- Каждый прогон пишет `MarketplaceJobLog` с `JobType::LISTING_CATALOG_SYNC_OZON`:
  `running` → `done` со счётчиками `products_fetched` / `listings_upserted` /
  `raw_records_stored`, либо `failed`. В `summary.error` кладётся **класс**
  исключения, а не текст (он может нести детали ответа внешнего API); формат
  один для всех ошибок, включая 429. Итог последнего прогона показывается на
  странице листингов.
- Терминальный статус журнала при ошибке пишется через DBAL
  (`MarketplaceJobLogFailQuery`), а не через ORM: сбой внутри чанковой
  транзакции закрывает `EntityManager` (`wrapInTransaction()` вызывает
  `close()`), и `persist()` подменил бы исходное исключение техническим,
  оставив запись в `running`.
- Взаимное исключение прогонов — блокировка `LockFactory` по
  `(companyId, connectionId)`, TTL 300 с с продлением на границах страниц и
  чанков (`RefreshOzonListingCatalogAction` принимает прогресс-колбэк). Короткий
  TTL не запирает подключение после аварийного завершения воркера, а продление
  не даёт lease протухнуть посреди живого обхода крупного каталога. Триггеров
  два (cron и кнопка); второй прогон отступает — без блокировки он удвоил бы
  запросы к Ozon. Проверка «уже идёт» в контроллере была бы гонкой, поэтому её
  там нет.
- Аварийно оборванный воркер (SIGKILL, OOM) оставляет запись в `running`:
  переводить просроченные прогоны в терминальный статус пока нечем. Это общее
  свойство `MarketplaceJobLog` для всех `JobType`, не только этого — вынесено
  в FOLLOW-UP.
- HTTP 429 поднимает `OzonCatalogRateLimitException`; handler логирует `warning`
  (ретрай, а не инцидент) и пробрасывает исключение как есть. Оборачивать его в
  `RecoverableMessageHandlingException` нельзя: Symfony считает
  `RecoverableExceptionInterface` retryable безусловно, в обход `max_retries`, и
  постоянный 429 крутился бы бесконечно, не доходя до failed-очереди. Обычное
  исключение оставляет в силе `retry_strategy` транспорта `async_sync`.
- Ответ Ozon с нарушенной структурой (`/v3/product/list` без `result.items` или
  без строкового `last_id`, `/v3/product/info/list` без `items`) поднимает
  `OzonCatalogApiException`. Тихо завершать обход нельзя: неполный каталог
  отчитался бы успехом.
- Ответ, из которого не извлеклось **ничего**, тоже поднимает
  `OzonCatalogApiException`. Для карточек счёт ведётся от числа **запрошенных**
  `product_id`, а не от числа элементов ответа: иначе `{"items":[]}` на непустой
  чанк дал бы `received = 0`, ни одно условие не сработало бы, и прогон молча
  отчитался бы успехом, не загрузив ничего.
- Обрабатываются только карточки запрошенных `product_id` (сверка по
  `items[].id`): ответ «не про тот чанк» не подменяет выборку.
- Частичный пропуск ошибкой не считается — один недостающий или мусорный товар
  не должен отменять ночную выгрузку, — но уходит в `warning` со счётчиками
  `requested` / `returned` / `usable` / `skipped`.
- Полнота обхода сверяется с `result.total`, который Ozon отдаёт на каждой
  странице: ноль собранных при непустом каталоге — `OzonCatalogApiException`,
  недобор — `warning` с `reported_total` / `collected` / `missing`. Без сверки
  оборванная пагинация выглядела бы полной выгрузкой. Перебор расхождением не
  считается: каталог мог вырасти по ходу обхода.
- Пустая страница в raw не сохраняется: `RawStorageFacade` отвергает батч без
  строк, а каталог, кратный размеру страницы, штатно отдаёт пустую последнюю
  страницу. Raw кладётся до интерпретации — при непригодном ответе сохранённый
  payload остаётся единственным свидетельством того, что прислал Ozon.
- Каталожный `DO UPDATE` выполняется только при
  `last_seen_at IS NULL OR EXCLUDED.last_seen_at > last_seen_at`. Прогон,
  начавшийся раньше, но завершившийся позже, не подменяет более свежий снимок.
  Сравнение строгое: `last_seen_at` имеет точность в секунду, и при `>=` два
  прогона, стартовавшие в одну секунду, снова перезаписывали бы друг друга.
  Внутри одного прогона повтора нет — у двух листингов одного товара разные
  `marketplace_sku`, то есть разные conflict-ключи.

### Marketplace: даты жизненного цикла листинга

- `MarketplaceListing.createdAt` — момент появления строки **у нас**; проставляется `#[ORM\PrePersist]`.
- `MarketplaceListing.marketplaceCreatedAt` (`?DateTimeImmutable`, колонка `marketplace_created_at`) — дата создания товара **на стороне маркетплейса**. Для Ozon источник — `items[].created_at` из `/v3/product/info/list`. Понятия разные, смешивать нельзя.
- `MarketplaceListing.lastSeenAt` (`?DateTimeImmutable`, колонка `last_seen_at`) — когда листинг последний раз встретился в выгрузке каталога маркетплейса. Пропажа из каталога **не** меняет `isActive`: разбор ручной.
- Оба поля nullable и не заполняются финансовым pipeline: их пишет только каталожная загрузка.

### Marketplace: выгрузка себестоимости

- `GET /marketplace/inventory/export-cost-price` формирует XLS по всем страницам текущей выборки `InventoryCostListingQuery` активной компании с фильтрами `marketplace`, `q`, `cost`, `product` и `barcode`. Требуется право чтения маркетплейсов.
- Одна строка на листинг. В A — первый баркод, в B — действующая на сегодня себестоимость. При отсутствии цены в B записывается число 0, в J — «Не установлена». Явно заданный ноль имеет статус «Установлена».

### Marketplace: теги листингов

- Entity: `MarketplaceListingTag` (таблица `marketplace_listing_tags`).
- Назначение: пользовательские теги листингов как аналитическое измерение (сезон, коллекция, статус продвижения).
- Поля: `id` (UUID v7), `companyId`, `name`, `slug`, `createdAt`.
- `slug` = `mb_strtolower(trim(name))`, уникален в паре `(company_id, slug)` — «Зима» / «зима» / «ЗИМА» это один тег.
- Связи «листинг ↔ тег» лежат в таблице `marketplace_listing_tag_assignments` **без ORM-маппинга**: все операции массовые и идут через
  `App\Marketplace\Infrastructure\Query\ListingTagAssignmentRepository` (DBAL). FK на `marketplace_listings` и `marketplace_listing_tags` — с `ON DELETE CASCADE`.
- Скоуп компании обеспечивается внутри SQL (`INSERT … SELECT … WHERE l.company_id = :companyId`), а не проверкой в PHP.
- Кросс-модульный доступ — только через `ListingTagFacade` (см. раздел Facade). Внутри модуля Marketplace контроллеры реестра листингов ходят в репозитории напрямую.
- Создание тега: на лету при назначении (`AssignListingTagAction`, реестр листингов; вставка `MarketplaceListingTagRepository::insertIfAbsent()` — `ON CONFLICT (company_id, slug) DO NOTHING`, одноимённый тег параллельного запроса переиспользуется) или без назначений — кнопка «Добавить» на странице `/marketplace/listings/tags` → `POST /api/marketplace/listings/tags/create` (`CreateListingTagAction`, `MARKETPLACE_WRITE`; 201 `{id, name}`, 409 `tag_name_conflict` при совпадении slug, 422 `tag_name_invalid`). Переименование, слияние и удаление — там же.
- Реестр `/marketplace/listings`: фильтр — `App\Marketplace\Application\DTO\ListingsFilter` (`filter` all/mapped/unmapped, `marketplace`, `q`, `tag` = uuid тега или `none`). Страница строит его `fromQuery()` (невалидное игнорируется, `q` обрезается до 100 символов), API — `fromPayload()` (невалидное → 422 `filter_invalid`). Поиск `q` — на сервере, без учёта регистра (`LOWER … LIKE`, `%`/`_` буквально) по `name`, `supplier_sku`, `marketplace_sku`. Список и выборка для назначения строятся одним запросом `MarketplaceListingsQuery` (`paginate()` / `matchingIds()`), порядок `created_at DESC, id DESC`.
- Фильтр по тегу выполняется через список id из `ListingTagAssignmentRepository` (`listingIdsByTags()` / `taggedListingIds()`) и `IN` / `NOT IN` в DQL: таблица связей не замаплена. Известное ограничение — рассчитано на тысячи листингов компании (на проде максимум 636 на 19.10.2026); при десятках тысяч переносить фильтр в SQL.
- Назначение `POST /api/marketplace/listings/tags/assign` (`MARKETPLACE_WRITE`): тело `{listingIds: [uuid…] (до 500) | filter: {…}, tagId | name}` — ровно одно из `listingIds` / `filter` (оба → 422 `listing_selection_required`, ни одного → 422 `listing_ids_required`). Режим `filter`: листинги находит `matchingIds()`, больше 5000 → 422 `filter_too_broad` без создания тега и связей. Ответ `{tagId, tagName, matched, assigned}`: `matched` — выбрано листингов компании, `assigned` — создано связей.
- Разметка через файл: `GET /marketplace/listings/tags-file` (`MARKETPLACE_READ`) — xlsx по фильтру реестра (`MarketplaceListingsQuery::exportRows()`, больше 5000 → flash), лист «Листинги» (`listing_id`, …, `Теги` через `;`, все ячейки текстовые), «Теги», «Инструкция» (`ListingTagsXlsxExporter`). `POST …/tags-file/upload` (`MARKETPLACE_WRITE`, CSRF `listing_tags_file`, только xlsx до 2 МБ и 5000 строк) — `ListingTagsFileReader` (колонки по заголовку) → предпросмотр обоих режимов без записи; `POST …/tags-file/apply` — строки из скрытого поля проверяются заново. `ImportListingTagsAction`: пустая ячейка не трогает листинг, `-` снимает все его теги; «добавить» дописывает, «заменить» оставляет ровно теги ячейки; листинги вне файла не трогаются; чужой/неверный/повторный `listing_id` и тег длиннее 50 — ошибка строки, строка пропускается; новые теги — `insertIfAbsent()` по slug. Применяется только план с отпечатком из предпросмотра (`ListingTagsImportOutdatedException`), пересчёт и запись — одна DBAL-транзакция Action; повтор того же файла — 0 изменений.

### Marketplace: категории листингов

- Entity: `MarketplaceListingCategory` (таблица `marketplace_listing_categories`): `id` (UUID v7), `companyId`, `name` (до 50), `slug` = `mb_strtolower(trim(name))`, `createdAt`; unique `(company_id, slug)`. FK на `companies` нет, как у тегов: при удалении компании таблицу чистить явно, после листингов.
- У листинга **не больше одной** категории: `marketplace_listings.category_id` (FK `ON DELETE RESTRICT`, индекс `idx_marketplace_listing_category`) и `category_source` (`ListingCategorySource`: `manual` | `rule`; оба NULL или оба заданы). В отличие от тегов, суммы по категориям складываются в итог.
- Запись массовая, через DBAL `ListingCategoryAssignmentQuery` (область компании в каждом SQL). `AssignListingCategoryAction`: ровно одно из списка id или `ListingsFilter` (больше 5000 → `ListingFilterTooBroadException` без изменений); `categoryId = null` снимает категорию; строки с той же категорией и источником не трогаются (`changed = 0` при повторе); все порции — одна транзакция Action. Ручное назначение пишет `manual`, правило — `rule`.
- `Create`/`Rename` — конфликт slug → `ListingCategoryNameConflictException` (и на `UniqueConstraintViolation` при гонке). `DeleteListingCategoryAction` удаляет только неиспользуемую категорию (`ListingCategoryInUseException` с числом листингов); гонку закрывает FK `RESTRICT`.
- UI: вкладка «Категории» `/marketplace/listings/categories` (`ListingCategoriesManageController`, число листингов — `countsByCategory()`); создание, переименование и удаление — обычные POST-формы (`/create`, `/{categoryId}/rename`, `/{categoryId}/delete`, CSRF `listing_categories`, `MARKETPLACE_WRITE`, flash; чужая категория → 404). Удаление используемой — `_confirm_modal` в blocked-режиме со ссылкой на реестр по категории.
- Реестр `/marketplace/listings`: колонка «Категория», фильтр `category=<uuid>|none` (`ListingsFilter::categoryId` / `withoutCategory`, тот же параметр в `filter` тела API), выбор категории в панели массовых действий. `POST /api/marketplace/listings/categories/assign` (`MARKETPLACE_WRITE`): `{listingIds (до 500) | filter, categoryId: uuid|null}` → `{matched, changed, categoryName}`; 422 `category_id_required` / `category_id_invalid` / `listing_selection_required` / `listing_ids_required` / `filter_invalid` / `filter_too_broad`, 404 `category_not_found`.
- Правила по категории площадки: `ListingCategoryRule` (таблица `marketplace_listing_category_rules`: `company_id`, `source_key`, `category_id` FK `ON DELETE CASCADE`; unique `(company_id, source_key)`). Ключ — `marketplace_listings.marketplace_data->>'category_key'`: Ozon `ozon:<description_category_id>:<type_id>` (`OzonProductCatalogNormalizer`), WB `wb:<subjectID>` рядом с `subject_id`/`subject_name` (`RefreshWbListingCatalogAction`, дописывает в `marketplace_data`). DBAL `ListingCategoryRuleQuery`: `upsert()` (`ON CONFLICT` — одно правило на ключ), `apply(companyId)` — один `UPDATE` листингов с `category_source` NULL или `rule`, ручное назначение не трогает, совпадающие строки не пишет; `unmatched()` / `rules()` — для экрана. Коммитит вызывающий: `SaveListingCategoryRuleAction` (upsert + apply в `wrapInTransaction`), загрузка каталога — `apply()` в транзакции чанка Ozon и в транзакции обновления WB. UI — на вкладке «Категории»: «Категории площадок без вашей категории» и «Правила», `POST /marketplace/listings/categories/rules` (`sourceKey`, `categoryId`, CSRF `listing_categories`, `MARKETPLACE_WRITE`; чужая категория → 404, неверный ключ → flash).
- Кросс-модульное чтение — `ListingCategoryFacadeInterface`. Категория — измерение при чтении: витрины (`me_day_line` и др.) её не хранят, переназначение не требует пересчёта.

### Marketplace: исправление двойного учёта Ozon в настройках

`POST /marketplace/pl-mappings/ozon/repair` — только active company, MARKETPLACE_WRITE,
CSRF по активной компании. `RepairOzonPlMappingAction` отключает конфликтующие
legacy `sale_revenue`/`return_refund`, только если их активные корректные реализации
уже на тех же статьях. Без replacements — отказ целиком, повтор — 0 изменений.
`SaveOzonPlMappingAction` используется create/edit/toggle только Ozon и запрещает
несоответствующий источник на стандартной статье с СПП и конфликт на одной статье.
Подписи `AmountSource::getDisplayNameForMarketplace()` сохраняют прежний текст всех
маркетплейсов кроме Ozon; `getOzonDescription()` даёт пояснение до/после скидки только UI.
На экране настроек Ozon статус месячной реализации берётся из обработанных полных месяцев
`OzonRealizationStatusQuery::processedMonths(companyId)`, GET не пишет данные.
CSRF для repair привязан к active company: `ozon_pl_mapping_repair_<companyId>`.
Оба Action сериализованы advisory lock `ozon_pl_mapping:<companyId>`. Другие marketplaces
сохраняют прежний путь. Формулы, категории, документы учёта не меняются.

### Marketplace: базовый (автоматический) маппинг в ОПиУ

Два независимых конфига в `config/marketplace/`, каждый со своим провайдером, preview- и apply-экшеном. Оба матчат категории ОПиУ по `pl_categories.code`, поэтому работают только на компании со стандартным деревом ОПиУ.

| | Затраты | Продажи и возвраты |
|---|---|---|
| Конфиг | `default_cost_mapping.yaml` | `default_sale_mapping.yaml` |
| Ключ правила | `cost_code` (`marketplace_cost_categories.code`) | `amount_source` (`AmountSource`) |
| Провайдер | `DefaultCostMappingYamlProvider` | `DefaultSaleMappingYamlProvider` |
| Preview / Apply | `PreviewDefaultCostMappingAction` / `ApplyDefaultCostMappingAction` | `PreviewDefaultSaleMappingAction` / `ApplyDefaultSaleMappingAction` |
| Writer | `DefaultCostMappingWriter` | `DefaultSaleMappingWriter` |
| Таблица | `marketplace_cost_pl_mappings` | `marketplace_sale_mappings` |
| Маршруты | `/marketplace/cost-pl-mapping/default/{preview,apply}` | `/marketplace/pl-mappings/default/{preview,apply}` |
| Консоль | `app:marketplace:cost-pl-mapping:apply-default` (без `--execute` — предпросмотр); ночной `app:marketplace:cost-pl-mapping:sync-default` (частичный режим, все активные SELLER-подключения) | `app:marketplace:sale-mapping:apply-default` (`--company-id` или `--all`; без `--execute` — предпросмотр) |
| Гейт | `app:marketplace:cost-pl-mapping:unmapped-check` (`UnmappedCostsQuery`, условие `PreflightCostsQuery::WITHOUT_PL_DECISION`) | — |

Все 14 штрафных категорий Ozon (`ozon_fines_*`, `ozon_defect_rate_*`, `ozon_penalty_undeliverable`) относятся к `OPEX_WH_PENALTIES`. Сторно уменьшает ту же статью. Сбор за увеличенное время отгрузки остаётся в прочих удержаниях.

Общие правила:

- `OzonPlMappingWarningsQuery::fetch(companyId)` обнаруживает активные `sale_revenue` / `return_refund`
  на стандартных статьях с СПП или той же статье, что соответствующий активный источник реализации.
  Предпросмотр показывает предупреждения без смены формул; автонастройка возвращает `warnings: list<string>`
  и блокирует apply целиком до явного исправления настройки. WB и отключённые правила не затрагиваются.
- **Существующее правило не перезаписывается.** Затраты дополняют только пустой `pl_category_id` (`WILL_FILL_EMPTY`), продажи не трогают ничего: активное правило на источник суммы → `SKIPPED_EXISTING`.
- Отсутствующая или не-`LEAF_INPUT` категория ОПиУ, **найденная на preview**, блокирует apply целиком (`hasBlockingIssues()`), а не пропускает строку. Исключение — `ApplyDefaultCostMappingCommand::$partial = true` (только ночной `sync-default`): такое правило получает статью **по образцу компании** — куда она относит свои включённые правила с тем же `pl_code` шаблона, только если все они указывают на одну статью LEAF_INPUT (`DefaultCostMappingSiblingResolver`, `CompanyCostPlTargetsQuery`); образцы сначала из того же маркетплейса, а если там у компании нет ни одного решения по этому `pl_code` (ни правила со статьёй, ни исключённого из ОПиУ) — из правил других маркетплейсов компании; разнобой или исключение внутри своего маркетплейса чужими образцами не перекрываются; выведенное правило со следующей ночи само становится образцом, а признак «по другому маркетплейсу» остаётся только в аудит-логе; без единогласного образца правило уходит в `blocked`, остальные применяются; затраты, оставшиеся вне ОПиУ, показывает гейт `unmapped-check`. Если категория исчезает, меняет код или тип уже во время записи, вставка этого правила не проходит и строка отчитывается как `skipped`; остальные правила сохраняются.
- Сумма строки продажи / возврата по `amount_source` — только `MarketplacePlAmountSql::saleAmount()` / `returnAmount()` (`Infrastructure/Query`): её используют проведение (`UnprocessedSalesQuery`, `UnprocessedReturnsQuery`, `MarkProcessedQuery`) и предпросмотр ОПиУ. Своя копия `CASE m.amount_source` в запросе — будущее расхождение предпросмотра с документом. `saleAmount(null)` — для запроса по нескольким маркетплейсам: выручка без СПП ветвится по `s.marketplace`.
- Правила продаж пишутся одной инструкцией `INSERT … SELECT` из `pl_categories`: категория перепроверяется по компании, коду и типу внутри самой вставки, а частичный индекс `uniq_active_sale_mapping_source` не даёт появиться второму активному правилу на источник суммы.
- Правила продаж создаются сразу активными; уникальный ключ `uniq_sale_mapping` включает `pl_category_id`, поэтому отключённое правило с той же целью занимает место — preview показывает это отдельным сообщением.
- Знак: у всех правил с `operation_type = return` обязателен `is_negative: true` (источники отдают возвраты положительными, а родитель-`SUBTOTAL` суммирует листья напрямую). Инвариант закреплён тестом `tests/Unit/Marketplace/Config/DefaultMappingConfigTest.php`, там же гварды на неизвестные `cost_code` / `pl_code`.
- Коды затрат WB частично динамические: `WbDeductionCalculator` слугифицирует неизвестные названия удержаний и режет их до 50 символов. Известные причины получают стабильные коды: добровольная выплата за товары — `wb_dobrovolnaya_vyplata_za_tovary`, складская утилизация — `wb_warehouse_disposal`. `external_id` сохраняет прежнюю reason-based идентичность, чтобы replay старого отчёта не создал дубль с новым кодом категории. Старые помесячные коды утилизации остаются в конфиге как исторические aliases до ремонта данных.
- Рекламные удержания WB с постоянным текстом («WB Медиа», подписка «Джем», аванс «Баллы за отзывы») внесены в `WbCostCategory` под теми же кодами, что даёт слугификация: `forDeductionName()` для них не нужен, группа аналитики — «Продвижение и реклама». «Добровольная выплата за товары» намеренно без правила ОПиУ (решение Владельца 26.09.2026).
- Услуги Ozon by-day разбираются по `OzonCostCategory::$accrualTypeNames`. Каждая услуга снимка справочника `tests/Fixtures/Marketplace/Ozon/accrual_types.json` либо размечена, либо стоит в `OzonCostCategoryTest::AWAITING_CLASSIFICATION` — тест падает на услуге без решения. Размечать только при однозначной категории, которая уже получала деньги; сомнительная услуга остаётся `ozon_unknown_<id>`: видимая очередь безопаснее тихой ошибки в строке ОПиУ.

### Marketplace: предпросмотр ОПиУ по тегам и проектам

Отчёт «что покажет ОПиУ, если провести нормализованные данные периода по текущему маппингу» с
колонками по тегам листингов или по проектам ОПиУ (переключатель). Ничего не пишет: ни документов ОПиУ, ни `pl_daily_totals`, ни
`document_id` у строк. Постановка — `docs/plan/marketplace-pl-preview-by-tags.md`.

- Факты — `Infrastructure\Query\PlPreviewFactsQuery::fetch(companyId, from, to, ?marketplace,
  byListing, excludedCostCategoryIds = [], byProject = false)`: `list<PlPreviewFactDTO(plCategoryId,
  ?listingId, amount, ?marketplace, ?projectId)>`, сумма в знаке строки документа `marketplace_pl`.
  `byProject` — разрез по маркетплейсу и проекту правила (`marketplace_sale_mappings.project_direction_id`;
  у затрат проекта правила нет — `null`), группы затрат при этом делятся и по маркетплейсу, как у
  проведения по маркетплейсу. Источники, правила и знаки — как у `CloseMonthStageAction`: продажи
  и возвраты (`MarketplacePlAmountSql`), затраты (модуль суммы группы «категория затрат × сторно»,
  у сторно знак правила обратный), «Реализация» Ozon (документ входит, если целиком внутри
  периода). Берутся **все** строки периода, проведённые или нет; `preliminary`-фильтры не
  применяются.
- Затраты: доля листинга — его сумма со знаком итога группы «категория затрат × сторно» (NULL
  `operation_type` — своя группа, как у проведения), поэтому сумма по листингам равна итогу. Итог
  «Итого» всё равно берётся вызовом с `byListing = false` — тем же путём, что проведение.
- Что не попадёт в ОПиУ: `PlPreviewCostCoverageQuery::fetch()` — затраты по «маркетплейс × категория»
  со статусом `PlPreviewCostStatus` (`mapped` / `excluded` — `include_in_pl = false` / `unmapped` —
  условие гейта `PreflightCostsQuery::WITHOUT_PL_DECISION` или затрата без категории) и нетто-суммой
  (начисления − сторно, модуль по группе, как у проведения). `fetchTotal()` — нетто всех затрат
  без джойна правил: сверка `итог = mapped + excluded + unmapped`. `PlPreviewSalesCoverageQuery` —
  покрытие продаж, возвратов и реализации Ozon (`PlPreviewSalesKind`): строки, естественная сумма,
  есть ли активное правило, по которому закрытие возьмёт сумму. Для продаж тождества сумм нет —
  одна продажа даёт несколько сумм по разным правилам.
- Реклама из статистики: учётные категории, которые покрывает рекламная статистика, —
  `Domain\PlPreview\AdStatisticsCostCategories::ledgerCategories()` с видом статистики каждой
  (`Enum\AdSpendKind`): Ozon `ozon_cpc` ← клики, `ozon_marketing_action` ← оплата за заказ; WB
  `wb_okazanie_uslug_wb_prodvizhenie` ← вся статистика (список в коде — свойство источника данных, не
  настройка компании). `codes()` — категории, целиком замещённые статистикой (клики, WB, предоплата
  `ozon_marketing_services`): отчёты по листингам их учёт не показывают. Оплату за заказ отчёт Ozon
  покрывает не целиком, поэтому её в `codes()` нет: Unit-экономика и карточки оставляют без товара
  `max(0, учёт − статистика оплаты за заказ)` (`payPerOrderCode()`); `allCodes()` — для «вне
  статистики». Расход по листингам — порт `Facade\PlPreviewAdSpendProviderInterface`
  (`PlPreviewAdSpendDTO`: по листингам, всего, `unallocated()`), реализация —
  `MarketplaceAds\Facade\PlPreviewAdSpendProvider` поверх `MarketplaceAdsFacade`. Порт в
  Marketplace, а не вызов `MarketplaceAdsFacade`: MarketplaceAds уже зависит от Marketplace.
- Расчёт рекламы под статистикой (`PlPreviewAdLedgerQuery` — правило категории со статьёй и
  `include_in_pl` и учётная сумма за период): из фактов по листингам категория исключается
  (`excludedCostCategoryIds`); вместо неё — расход статистики каждого листинга со знаком правила,
  а остаток «учёт − статистика по листингам» (статистика без товара + расхождение) — на статье без
  листинга, то есть в «Общих». «Итого» — учёт, как было. Сверка — `PlPreviewAdReconciliationDTO`
  (учёт, статистика, на товарах, без товара, расхождение, вид `kind`) в `MarketplacePlPreviewReport::$adReconciliation` —
  строка на категорию, у Ozon две; «вне статистики» статьи — только на первой строке статьи.
  На экране — пометка над таблицей и блок «Реклама: учёт и статистика», в xlsx — раздел листа «Сверка».
- Сборка — `Application\Action\BuildMarketplacePlPreviewAction(BuildMarketplacePlPreviewCommand(companyId,
  from, to, ?marketplace, ?tagIds, mode = PlPreviewColumnMode::TAGS, ?projectIds))` →
  `MarketplacePlPreviewReport` (`mode` — режим колонок). Режим `PROJECTS`: колонки `project:<id>` —
  выбранные проекты компании (`CompanyFacade::listProjectDirections()`, порядок дерева,
  `MarketplacePlPreviewColumn::$level`, отступ «— » — `indentedLabel()` на экране и в xlsx, без
  свёртки сумм в родителя; чужие id отбрасываются); проект факта — проект правила, иначе проект
  SELLER-подключения маркетплейса (как `CloseMonthStageAction`); проект, которого нет среди
  проектов компании, — в `no_project` с предупреждением (проведение на нём падает);
  `no_project` («Без проекта») — только если в ней есть ненулевая сумма; сумма невыбранного проекта
  не выводится. Реклама в этом режиме — учётной суммой (без раскладки по статистике), сверка
  `adReconciliation` считается в обоих режимах. Все проекты выбраны → колонки = «Итого». Режим
  `TAGS` — колонки (`PlPreviewColumnKind`):
  `tag:<id>` — полная сумма листинга в каждый его тег (`tagsOverlap`, если листинг попал в два
  выбранных тега); `common` — факты без листинга и листингов без единого тега компании (не зависит
  от фильтра тегов); `total` — факты без разреза по листингам. Дерево — один вызов
  `FinanceFacade::calculatePlPreview()`. Теги листингов — `tagsForListings()` порциями по 5000.
  Период: `from ≤ to`, не длиннее 366 дней, иначе `MarketplacePlPreviewPeriodException`
  Предупреждения: конфликты источников Ozon; месяцы с начислениями Ozon без обработанной месячной реализации; ошибки формул дерева; документы «Реализации» Ozon, которые период режет
  (`PlPreviewSalesCoverageQuery::fetchPartialRealizationPeriods()` — проведение берёт документ только
  целиком); маркетплейсы с данными, у SELLER-подключения которых нет проекта (`PLRegisterUpdater`
  пропускает операции без проекта; у затрат проект — только из подключения).
- Экран — вкладка «Предпросмотр ОПиУ» раздела «Маркетплейсы» и подпункт бокового меню
  «Маркетплейсы → Предпросмотр ОПиУ» (`partials/_sidebar_marketplace`): `GET /marketplace/pl-preview`
  (`marketplace_pl_preview_index`, `PlPreviewController`, `MARKETPLACE_READ`). Параметры —
  `Application\PlPreview\PlPreviewFilter::fromQuery()`: `dateFrom`, `dateTo` (по умолчанию —
  текущий месяц по сегодня, МСК), `marketplace`, `columns=tags|projects` (по умолчанию `tags`), `tags[]` (нет параметра — все теги; `tags_set=1` без `tags[]` — ни одного), `projects[]`/`projects_set=1` — так же для проектов, `empty=1`;
  мусор — значения по умолчанию. Ошибка периода — сообщение на странице, не 500.
- Выгрузка — `GET /marketplace/pl-preview/xlsx` (`marketplace_pl_preview_xlsx`,
  `PlPreviewXlsxController`, `Infrastructure\Export\PlPreviewXlsxExporter`): тот же фильтр и
  тот же отчёт, листы «ОПиУ по тегам» («ОПиУ по проектам» в режиме проектов), «Не попадёт в ОПиУ», «Исключено», «Сверка»; суммы — числами
  с форматом выгрузки ОПиУ, названия — текстовыми ячейками (строка на «=» не становится формулой).
  Ошибка периода — flash и redirect на вкладку.
- Выгрузка строками для план-факта — `GET /marketplace/pl-preview/rows-xlsx`
  (`marketplace_pl_preview_rows_xlsx`, `PlPreviewRowsXlsxController`, `MARKETPLACE_READ`), формат
  `PlPreviewRowsXlsxExporter::FORMAT_VERSION` = `1.3` (в режиме проектов `column_kind` =
  `project`/`no_project`, `tag_id`/`tag_name` несут id и название проекта; «Паспорт» — `projects`), постановка — `docs/plan/TZ_vygruzka_plan_fakt.md`.
  `Application\Action\BuildPlPreviewRowsExportAction` → `Application\DTO\PlPreviewRowsExport`
  (`from`, `to`, `channels`, `?all`): канал задан — один отчёт, `all = null`; не задан — общий
  отчёт и по отчёту `BuildMarketplacePlPreviewAction` на канал из объединения SELLER-подключений
  компании и каналов с данными периода общего отчёта (затраты, продажи, реклама), по значению enum.
  Файл `pl-rows_<from>_<to>.xlsx`, листы: «Данные» (канал × колонка × все строки дерева, `empty` не
  влияет; поля `period_from`…`format_ver`; `MONEY`/`QTY` — 2 знака, `PERCENT`/`RATIO` — доля),
  «Паспорт» (`key`/`value`/`label`: счётчики строк, затраты по статусам на канал,
  `check_channels_vs_all_<код|id>` — «Итого» каналов − общий только для `MONEY`/`QTY`, подписи полей),
  «Покрытие» (`cost`/`sales`/`unplaced`; у `unplaced` в `category_code` — id статьи), «Реклама»,
  «Предупреждения» — по отчётам каналов; предупреждение общего отчёта, которого нет ни у одного
  канала, — с пустым `marketplace`. Каналы в файле — по алфавиту `value`.
  Тексты — `StringCell`. На вкладке обе выгрузки — пункты меню кнопки «Скачать xlsx».

### `MarketplaceConnection` — поля

| Поле | Тип | Описание |
|---|---|---|
| `id` | `string` (UUID) | PK |
| `company` | `Company` | ManyToOne (legacy паттерн) |
| `marketplace` | `MarketplaceType` | WB, Ozon и др. |
| `connectionType` | `MarketplaceConnectionType` | Тип подключения: `SELLER` (финансы/продажи/остатки) или `PERFORMANCE` (реклама). Дефолт — `SELLER` |
| `apiKey` | `string` | Ключ API (для Ozon Performance — `client_secret`) |
| `clientId` | `?string` | Client-Id для Ozon Seller API / `client_id` для Ozon Performance |
| `name` | `?string` (≤ 100) | Название магазина от Владельца; `rename()` срезает пробелы, пустое → `null`. На странице кабинет называется по Seller, иначе по Performance, иначе по маркетплейсу |
| `isActive` | `bool` | Активно ли подключение |
| `lastSyncAt` | `?DateTimeImmutable` | — |
| `lastSuccessfulSyncAt` | `?DateTimeImmutable` | — |
| `lastSyncError` | `?string` | Текст последней ошибки синхронизации; перезаписывается любой следующей ошибкой |
| `authStatus` | `MarketplaceConnectionAuthStatus` | `OK` / `FAILED`. Ставит конвейер загрузки, а не Владелец: маркетплейс отзывает ключ молча. `FAILED` означает «ключ не принимается» и останавливает выборку крона: `ActiveSellerConnectionsQuery::executeSyncable()`, для финотчёта WB — `ActiveWbConnectionsQuery::executeSyncable()` (планировщик, `wb-financial-reports:orchestrate`, ночной sync), для Ozon — `ActiveOzonConnectionsQuery::executeSyncable()` (ночные `ozon-financial-reports:sync` и `ozon-listing-catalog:sync`; ручной запуск по компании берёт подключение как есть); `execute()` отдаёт и `FAILED` — для диагностики |
| `authFailedAt` | `?DateTimeImmutable` | Момент ПЕРВОГО отказа в текущей серии — дата, с которой данные перестали грузиться |
| `authFailureCount` | `int` | Отказов аутентификации подряд; успех обнуляет. Порог перехода в `FAILED` — `RecordConnectionAuthResultAction::AUTH_FAILURE_THRESHOLD` (3) |
| `settings` | `?array` | JSON с дополнительными настройками (напр. `project_direction_id`) |
| `createdAt` / `updatedAt` | `DateTimeImmutable` | — |

**Уникальность:** `UniqueConstraint` по `(company_id, marketplace, connection_type)` — одна компания может иметь два подключения к одному маркетплейсу (Seller + Performance), но только по одному каждого типа.

### Страница «Подключения» (`/marketplace/connections`)

- Живая зона `Marketplace` (ADR 2026-12-18).
- Строка — кабинет: `MarketplaceCabinetView::group()` (`src/Marketplace/DTO/`) склеивает Seller и Performance одного маркетплейса.
- Статус подключения — `MarketplaceConnectionState::of()`: `KEY_REJECTED` (`authStatus` FAILED, приоритет) → `FAILED` (выключено с `lastSyncError`) → `DISABLED` → `LOADING` (Seller без `lastSyncAt`) → `ACTIVE`. `label()`/`tone()` — единственный источник подписи; ручная синхронизация доступна при `allowsManualSync()` (ACTIVE, LOADING), сервер проверяет отказ ключа сам.
- Опрос первичной загрузки: `GET /marketplace/connection/{id}/status` (`marketplace_connection_status`, по компании) отдаёт `state` — значение `MarketplaceConnectionState`; когда оно уходит из `loading`, страница перезагружается, бейдж и действия рисует только сервер.

### `MarketplaceSyncFacade` (`src/Marketplace/Facade/MarketplaceSyncFacade.php`)

```php
// Активные SELLER-подключения ОДНОЙ компании: по одному на кабинет продавца.
// Ingestion ходит сюда за парами (компания, маркетплейс) — прямой вызов
// Marketplace\Infrastructure\Query нарушил бы границу модулей.
activeSellerConnections(string $companyId): list<ActiveSellerConnectionDTO>

// Страница реестра ВСЕХ компаний, keyset-курсор по connectionRef.
// @companyScopeExempt — системный обход для cron.
activeSellerConnectionsPage(int $limit, ?string $afterConnectionRef = null): list<ActiveSellerConnectionDTO>
// ActiveSellerConnectionDTO: connectionRef, companyId, marketplace

// Последняя контрольная сверка итогов Ozon (OzonTransactionTotalsCheck),
// пересекающая период компании. Потребитель — Ingestion ReconciliationQuery.
// Сущность наружу не отдаётся. null — сверки за период нет.
findLatestOzonTotalsCheck(string $companyId, DateTimeImmutable $periodFrom, DateTimeImmutable $periodTo): ?OzonTotalsCheckDTO
// OzonTotalsCheckDTO (Application/DTO): ozonTotals (array, ключ total_minor), checkedAt

// Переобработать затраты сохранённого raw-документа (kind = costs); возвращает число строк.
// Потребители внутри модуля: ReprocessMarketplaceCostsCommand, ReprocessCostsMessageHandler.
processCostsFromRaw(string $companyId, string $rawDocId): int
```

Два метода, а не один с nullable-параметром: межкомпанейский проход нельзя
получить случайно, попросив «просто подключения», — он назван отдельно, требует
явного лимита и несёт документированный `@companyScopeExempt`. Курсор keyset, а
не OFFSET: подключение, добавленное или отключённое между страницами, сдвинуло
бы OFFSET, и одно подключение обработалось бы дважды, а другое — ни разу.

Легаси `marketplace:sync` и `syncSales/syncCosts/syncReturns` удалены 23.09.2026
(`docs/tasks/marketplace-legacy-sync-removal/`): WB-путь был fail-fast заглушкой,
Ozon-путь ходил через `FetchMarketplaceDataCommand` на `/v2/finance/transaction/list`.
Живые пути — `app:marketplace:wb-financial-reports:{sync,orchestrate}`,
`app:marketplace:ozon-financial-reports:sync` и Ingestion accrual.

### `LegacyPlPreviewFacadeInterface` (`src/Marketplace/Facade/LegacyPlPreviewFacade.php`)

```php
// Что текущий расчёт отнёс бы на статьи ОПиУ за период («Итого» предпросмотра ОПиУ), в знаке строки
// документа marketplace_pl. Только чтение; потребитель — MarketplacePlProjection (колонка сравнения).
// @return array<string, string> plCategoryId → сумма
amountsByCategory(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to, ?string $marketplace = null): array
```

### `ListingCategoryFacadeInterface` (`src/Marketplace/Facade/ListingCategoryFacadeInterface.php`)

```php
// Справочник категорий листингов компании, по имени
// @return list<ListingCategoryDTO> {id, name}
list(string $companyId): array

// Категории по набору листингов одним запросом (порциями по 5000).
// Листинги без категории и чужой компании в ответ не попадают.
// @param list<string> $listingIds
// @return array<string, string> listingId → categoryId
categoriesForListings(string $companyId, array $listingIds): array
```
Только чтение, ничего не коммитит. Реализация — `ListingCategoryFacade`.

### `ListingTagFacade` (`src/Marketplace/Facade/ListingTagFacade.php`)

```php
// Справочник тегов листингов компании (для фильтров/автоподсказки)
// @return list<ListingTagDTO> {id, name}
list(string $companyId): array

// Листинги компании, помеченные заданными тегами.
// matchAll=false — любой из тегов; matchAll=true — все теги сразу. Пустой $tagIds → [].
// @param list<string> $tagIds
// @return list<string> listingId
listingIdsByTags(string $companyId, array $tagIds, bool $matchAll = false): array

// Теги по набору листингов одним запросом (без N+1 в списочных таблицах)
// @param list<string> $listingIds
// @return array<string, list<ListingTagDTO>> ключ — listingId
tagsForListings(string $companyId, array $listingIds): array
```
Потребитель: `MarketplaceAnalytics` (фильтр `tags[]` + колонка тегов в расширенной юнит-экономике).

### `WbFinanceThrottleFacade` (`src/Marketplace/Facade/WbFinanceThrottleFacade.php`)

```php
// Троттлинг WB finance sales-reports. За фасадом — тот же WbFinanceRateLimiter
// (limiter.wb_finance + Redis cooldown), что у SyncWbFinancialReportDayHandler:
// 429 в одном потоке тормозит оба.
// null — слот зарезервирован, запрос можно отправлять; иначе — сколько ждать и
// почему (sharedCooldown=true — общий cooldown после 429, false — локальный бакет).
reserveSalesReportsSlot(string $sellerBucketId): ?WbFinanceThrottleDTO

// Зафиксировать 429 от WB общим cooldown; возвращает секунды ожидания.
registerSalesReportsRemote429(string $sellerBucketId, ?int $retryAfterSeconds, int $defaultSeconds): int
// WbFinanceThrottleDTO (Application/DTO): waitSeconds, sharedCooldown
```
Потребители: `Ingestion` (`WbFinanceReportClient`), внутренние эндпоинты квоты для wb-fetcher (`WbFinanceSalesReports*Controller`, контракт `wb-finance-quota` v1).

### `CostCategoryCatalogFacade` (`src/Marketplace/Facade/CostCategoryCatalogFacade.php`)

```php
// Справочники категорий затрат как данные; правила группировки — у потребителя.
// Без зависимостей: каталоги OzonCostCategory / WbCostCategory статические.
// Ozon: breakdownGroup = xlsxGroup, unitBucket = null; при повторе кода — первое вхождение.
// @return array<string, CostCategoryGroupsDTO> ключ — category code
ozonCostCategoryGroups(): array
wbCostCategoryGroups(): array
// CostCategoryGroupsDTO (Application/DTO): widgetGroup, breakdownGroup, ?unitBucket
```
Потребитель: `MarketplaceAnalytics` (`MarketplaceCostAnalyticsGroupResolver`).

### `MarketplaceFacade` (`src/Marketplace/Facade/MarketplaceFacade.php`)

```php
// Постраничный read-контракт для внешнего маппинга (без фильтра по Catalog product).
// Включает неактивные листинги; page >= 1, perPage 1..100, search до 100 символов.
// Страница за концом: пустые items при сохранённом totalItems.
paginateListingsForExternalMapping(string $companyId, ?string $marketplace, ?string $search, int $page = 1, int $perPage = 25): ListingMetaPageDTO

// Состояние аутентификации подключения. Точка входа для модуля Ingestion:
// обработчик синхронизации узнаёт про 401/403 первым, но сущности чужого
// модуля не трогает. Возвращают true, когда состояние ТОЛЬКО ЧТО
// изменилось, — по этому событию пишется один агрегированный error.
recordConnectorAuthFailure(string $companyId, string $connectionId): bool
recordConnectorAuthSuccess(string $companyId, string $connectionId): bool

// Подключения компании, чей ключ перестал приниматься (баннер в кабинете)
// @return array{connectionId: string, marketplace: string, marketplaceName: string, connectionType: string, authFailedAt: ?DateTimeImmutable}[]
getBrokenConnections(string $companyId): array

// Подписи кабинетов для отчётов нового контура: connection_ref (id подключения) → подпись. Название магазина,
// иначе «Ozon · Client-Id» / имя площадки; подключения у компании нет (удалено, чужое, не uuid) — «Нет подключения ·
// 4 знака id», без данных о нём. Совпавшие подписи — с хвостом id. Порядок: площадка, подпись; без подключения — в конце.
// Read-only. Потребители: «Экономика SKU» (API и «Динамика»), «Качество данных».
// @return array<string, array{label: string, marketplace: ?string, named: bool}>
getConnectionLabels(string $companyId, array $connectionIds): array

// Рекламные расходы по листингу и дате
// @return AdvertisingCostDTO[]
getAdvertisingCostsForListingAndDate(string $companyId, string $listingId, \DateTimeImmutable $date): array

// Заказы по листингу и дате
// @return OrderDTO[]
getOrdersForListingAndDate(string $companyId, string $listingId, \DateTimeImmutable $date): array

// Продажи по листингу и дате
// @return SaleData[]
getSalesForListingAndDate(string $companyId, string $listingId, \DateTimeImmutable $date): array

// Возвраты по листингу и дате
// @return ReturnData[]
getReturnsForListingAndDate(string $companyId, string $listingId, \DateTimeImmutable $date): array

// Затраты по листингу и дате
// @return CostData[]
getCostsForListingAndDate(string $companyId, string $listingId, \DateTimeImmutable $date): array

// Затраты листингов (listing_id IS NOT NULL) по категориям за период — строки товаров
// Unit-экономики. Учётные рекламные категории (AdStatisticsCostCategories::codes())
// исключены: реклама в этих строках — статистика MarketplaceAds. Только чтение.
// @return array<string, list<ListingCostCategoryAggregateDTO>> по listingId
getCostAggregatesByListing(string $companyId, ?string $marketplace, \DateTimeImmutable $from, \DateTimeImmutable $to): array

// Затраты без листинга (listing_id IS NULL) по категориям за период — строка «Не
// распределено по товарам» в Unit-экономике. Рекламные категории под статистикой
// и предоплата рекламного баланса (AdStatisticsCostCategories::codes(): ozon_cpc,
// WB «Продвижение», ozon_marketing_services) исключены. Только чтение.
// @return list<UnallocatedCostCategoryAggregateDTO> расход > 0, сторно уменьшает
getUnallocatedCostAggregates(string $companyId, ?string $marketplace, \DateTimeImmutable $from, \DateTimeImmutable $to): array

// Активные листинги компании (опционально — фильтр по маркетплейсу)
// @return ActiveListingDTO[]
getActiveListings(string $companyId, ?string $marketplace): array

// Найти листинг по ID и компании
findListingById(string $companyId, string $listingId): ?ActiveListingDTO

// Все листинги (включая неактивные) по marketplace SKU (родительский артикул / nm_id в WB)
// Нужен для исторических рекламных отчётов, где листинг мог быть деактивирован позже
// @return list<array{id: string, parentSku: string}>
findListingsByMarketplaceSku(string $companyId, string $marketplace, string $marketplaceSku): array

// Bulk-вариант findListingsByMarketplaceSku: один запрос на набор SKU, сгруппирован по parentSku.
// SKU без листингов в результате отсутствуют.
// @param  string[] $marketplaceSkus
// @return array<string, list<array{id: string, parentSku: string}>> parentSku => listings
findListingsByMarketplaceSkus(string $companyId, string $marketplace, array $marketplaceSkus): array

// Inventory использует этот метод как первый шаг маппинга:
// sourceSku → listings (0 => unmapped, 1 => mapped, >1 => ambiguous)

// Точное пакетное сопоставление вариантов маркетплейса с листингами.
// MarketplaceListing.marketplaceVariantId хранит chrtId для Wildberries.
// @param list<string> $marketplaceVariantIds
// @return array<string, array{id: string, parentSku: string, variantId: string, size: string}>
findListingsByMarketplaceVariantIds(string $companyId, string $marketplace, array $marketplaceVariantIds): array

// Bulk-запрос продаж для набора листингов за одну дату (GROUP BY listing_id)
// Листинги без продаж отсутствуют в результате (caller сам подставляет 0)
// @param  string[]           $listingIds
// @return array<string, int> listingId => суммарное количество
getSalesQuantitiesForListings(string $companyId, array $listingIds, \DateTimeImmutable $date): array

// Себестоимость по листингу и дате (null если не задана)
getCostPriceForListing(string $companyId, string $listingId, \DateTimeImmutable $date): ?string

// Себестоимость набора листингов на дату одним запросом, по правилам getCostPriceForListing():
// действующая запись, иначе самая ранняя; без записей или с нулевой ценой — нет в результате
// @param  list<string>          $listingIds
// @return array<string, string> listingId => decimal-string
getCostPricesForListingsOnDate(string $companyId, array $listingIds, \DateTimeImmutable $date): array

// Список категорий затрат для формы маппинга юнит-экономики
// @return array<array{id: string, code: string, name: string}>
getCostCategoriesForCompany(string $companyId, string $marketplace): array

// Получить учётные данные подключения к API маркетплейса (для кросс-модульного доступа,
// например из MarketplaceAds к Ozon Performance API). connectionType обязателен — caller
// должен явно указать SELLER или PERFORMANCE.
// @return array{api_key: string, client_id: ?string}|null
getConnectionCredentials(string $companyId, MarketplaceType $marketplace, MarketplaceConnectionType $connectionType, ?string $connectionRef = null): ?array

// Безопасный публичный контракт активных Ozon SELLER-подключений
// (без apiKey / clientSecret / settings / credentials)
// @return list<array{connectionId: string, companyId: string, marketplace: string, connectionType: string, clientId: ?string}>
getActiveOzonSellerConnections(?string $companyId = null): array

// Безопасный публичный контракт активных Wildberries SELLER-подключений
// @return list<array{connectionId: string, companyId: string, marketplace: string, connectionType: string}>
getActiveWbSellerConnections(?string $companyId = null): array

// Пакетный резолв listingId → productId|null. Используется Inventory модулем
// для маппинга raw API ответов в StockSnapshot записи. IDOR-защита через
// WHERE company_id, чужие листинги отсутствуют в результате. Для orphan-
// листингов (product = null) возвращается null. Limit 5000 listingIds за вызов.
// @param  array<string>             $listingIds
// @return array<string, string|null> map listingId → productId|null
resolveListingsToProducts(string $companyId, array $listingIds): array

// Баркоды листингов компании по маркетплейсу, ключ — баркод. Inventory запрашивает по ним
// остатки склада продавца WB (FBS) и маппит ответ на листинг.
// @return array<string, array{listingId: string, marketplaceSku: string, marketplaceVariantId: ?string}>
getListingBarcodes(string $companyId, string $marketplace): array

// Загружает активные и находящиеся в корзине WB Product Cards для SELLER-подключения
// и атомарно обновляет MarketplaceListing.marketplaceVariantId (chrtId), isActive и barcodes.
// Токен должен иметь категорию Content или Promotion.
refreshWbListingCatalog(string $companyId, string $connectionId): int

// Активные Ozon PERFORMANCE-подключения (всех компаний при $companyId = null): connectionId, companyId, marketplace, connectionType, clientId
getActiveOzonPerformanceConnections(?string $companyId = null): array
// Возвраты за период по листингам; ключ результата — listingId
getReturnAggregatesByListing(string $companyId, ?string $marketplace, \DateTimeImmutable $from, \DateTimeImmutable $to): array<string, ListingReturnAggregateDTO>
// Метаданные листингов компании по списку id; ключ результата — id листинга
getListingsMetaByIds(string $companyId, list<string> $listingIds): array<string, ListingMetaDTO>
```

**Inventory mapping-контракт через Facade:**
- Ozon `sourceSku` → `MarketplaceFacade::findListingsByMarketplaceSkus(companyId, marketplace, sourceSkus)`;
- Wildberries `sourceSku` содержит `chrtId` размера и маппится через `MarketplaceFacade::findListingsByMarketplaceVariantIds(companyId, marketplace, marketplaceVariantIds)`;
- Wildberries FBS (склад продавца): `sourceSku` — баркод, маппится через `MarketplaceFacade::getListingBarcodes(companyId, marketplace)`;
- найденные `listingId` → `MarketplaceFacade::resolveListingsToProducts(companyId, listingIds)`;
- Inventory не импортирует напрямую Marketplace repository/service;
- связь с MarketplaceListing в `StockSnapshot` хранится как `listingId: ?string` (без ManyToOne).

### Query — Marketplace

> Read-model на DBAL для страницы продаж и JSON-экспорта. Возвращает `QueryBuilder`
> вместо массива — индексная страница оборачивает его в Pagerfanta-адаптер,
> экспорт делает `executeQuery()->fetchAllAssociative()` напрямую.

#### `SalesListQuery` (`src/Marketplace/Infrastructure/Query/SalesListQuery.php`)

```php
// Читает marketplace_sales + marketplace_listings (INNER JOIN по listing_id).
// SELECT покрывает 10 колонок, ORDER BY sale_date DESC.
// Все фильтры применяются через DBAL parameter binding:
//   - companyId    — обязательный (IDOR);
//   - marketplace  — опциональный (значение enum MarketplaceType);
//   - from / to    — опциональный диапазон sale_date, границы ВКЛЮЧИТЕЛЬНЫЕ
//                    (`>=` и `<=`), формат Y-m-d (sale_date в БД — тип DATE).
buildQueryBuilder(
    string $companyId,
    ?string $marketplace,
    ?\DateTimeImmutable $from = null,
    ?\DateTimeImmutable $to = null,
): \Doctrine\DBAL\Query\QueryBuilder
```

### `src/Marketplace/Enum/MarketplaceRawFormat.php`

```php
enum MarketplaceRawFormat: string
{
    case OZON_TRANSACTION_LIST_V3 = 'ozon::v3/finance/transaction/list';        // снят Ozon 09.09.2026, документы остаются
    case OZON_ACCRUAL_BY_DAY = 'ozon::v1/finance/accrual/by-day';               // замена v3
    case OZON_REALIZATION_V2 = 'ozon::v2/finance/realization';
    case OZON_MUTUAL_SETTLEMENT_V1 = '/v1/finance/mutual-settlement';
    case WB_FINANCE_SALES_REPORTS_DETAILED = 'wildberries::finance-sales-reports-detailed';
    case WB_REPORT_DETAIL_BY_PERIOD = 'wildberries::reportDetailByPeriod';      // легаси WB, документы до 14.05.2026

    public static function tryFromApiEndpoint(?string $apiEndpoint): ?self;
}
```

Поколение API, из которого получен сырой документ. Значения равны
`marketplace_raw_documents.api_endpoint` — колонка заполнена на всех документах,
поэтому различение форматов не потребовало миграции. Перечислены все значения,
реально встречающиеся на PROD.

**Контракт выбора классификатора строк.** `RowClassifierInterface::supports()`
и `RowClassifierRegistry::get()` принимают тот же `?MarketplaceRawFormat $format`
и по той же причине: реестр возвращает первый подошедший, а строки by-day имеют
совсем другую форму, чем операции снятого v3. `OzonReportRowClassifier` отвергает
`OZON_ACCRUAL_BY_DAY`, `OzonAccrualByDayRowClassifier` claims только его, WB
формат игнорирует.

**Разбор by-day.** Строка by-day — начисление, а не операция: одно начисление
`POSTING` несёт и выручку, и комиссию, и услуги. Поэтому классификатор решает
только «продажа или возврат» (по знаку `sale_amount`), а затраты читает
`OzonAccrualCostsRawProcessor` из документа целиком — тем же приёмом, каким это
уже сделано для легаси-формата.

Документ by-day несёт две части: `accruals` — строки конвейера, и
`service_types` — справочник `/v1/finance/accrual/types`. Справочник хранится в
документе, а не отдельно: документ переобрабатывается и через месяц, а
справочник к тому времени изменится.

**Контракт выбора процессора.** `MarketplaceRawProcessorRegistry::get()` и
`MarketplaceRawProcessorInterface::supports()` принимают четвёртым аргументом
`?MarketplaceRawFormat $format`:

- `null` — «формат не передан». Так ходят вызывающие, которые о форматах не
  знают; легаси-процессоры такой документ принимают, поведение прежнее.
- переданный формат — процессор обязан заявить его явно. Ozon-процессоры
  продаж, затрат и возвратов принимают только `OZON_TRANSACTION_LIST_V3`:
  реестр возвращает ПЕРВЫЙ подошедший, и без явного различения они затеняли бы
  процессоры by-day порядком сервисов в контейнере.
- WB-процессоры формат игнорируют: у Wildberries два поколения отчёта уже
  сосуществуют под одним `document_type` и обслуживаются теми же процессорами.

`ProcessMarketplaceRawDocumentAction` выводит формат из `apiEndpoint` документа.
Пустой `apiEndpoint` даёт `null` и прежнее поведение; **незнакомый непустой**
бросает `UnrecoverableMessageHandlingException` до любой обработки — отдать
такой документ легаси-процессору значило бы молча создать финансовые записи по
чужой схеме.

### `src/Marketplace/Enum/AdvertisingType.php`

```php
enum AdvertisingType: string
{
    case CPC = 'cpc';
    case OTHER = 'other';
    case EXTERNAL = 'external';
}
```

### `src/Marketplace/Enum/FinancialReportSyncStatus.php`

```php
enum FinancialReportSyncStatus: string
{
    case QUEUED = 'queued';
    case LOADING = 'loading';
    case RAW_LOADED = 'raw_loaded';
    case PROCESSING = 'processing';
    case SUCCESS = 'success';
    case EMPTY = 'empty';
    case FAILED = 'failed';
    case FAILED_FINAL = 'failed_final';
    case AUTH_FAILED = 'auth_failed';
    case CONFLICT = 'conflict';
}
```

### `src/Marketplace/Enum/FinancialReportSyncMode.php`

```php
enum FinancialReportSyncMode: string
{
    case INITIAL = 'initial';
    case DAILY = 'daily';
    case REFRESH_14D = 'refresh_14d';
    case MISSING = 'missing';
    case MANUAL = 'manual';
    case POLL = 'poll';
}
```

### `src/Marketplace/Enum/OrderStatus.php`

```php
enum OrderStatus: string
{
    case ORDERED = 'ordered';
    case DELIVERED = 'delivered';
    case RETURNED = 'returned';
    case CANCELLED = 'cancelled';
}
```

### `src/Marketplace/Enum/DefaultSaleMappingPreviewStatus.php`

```php
enum DefaultSaleMappingPreviewStatus: string
{
    case WILL_CREATE = 'will_create';
    case SKIPPED_EXISTING = 'skipped_existing';
    case MISSING_PL_CATEGORY = 'missing_pl_category';
    case INVALID_TARGET_CATEGORY = 'invalid_target_category';
}
```
`MISSING_PL_CATEGORY` и `INVALID_TARGET_CATEGORY` блокируют применение целиком
(`DefaultSaleMappingPreviewResult::hasBlockingIssues()`).

### `src/Marketplace/Enum/PipelineStatus.php`

```php
enum PipelineStatus: string
{
    case LOADING   = 'loading';
    case PENDING   = 'pending';
    case RUNNING   = 'running';
    case COMPLETED = 'completed';
    case FAILED    = 'failed';

    public function getLabel(): string;     // Загружается / Ожидает / Выполняется / Завершён / Ошибка
    public function isTerminal(): bool;     // true для COMPLETED, FAILED
    public function isRunning(): bool;      // true для RUNNING
}
```

### `src/Marketplace/Enum/OzonTransactionTotalsCheckStatus.php`

```php
enum OzonTransactionTotalsCheckStatus: string
{
    case OK      = 'ok';
    case WARNING = 'warning';
    case FAILED  = 'failed';
    case SKIPPED = 'skipped';

    public function getLabel(): string;     // Успешно / Предупреждение / Ошибка / Пропущено
    public function isSuccessful(): bool;   // true только для OK
    public function isBlocking(): bool;     // true только для FAILED
}
```

### `src/Marketplace/Enum/PipelineStep.php`

```php
enum PipelineStep: string
{
    case SALES   = 'sales';
    case RETURNS = 'returns';
    case COSTS   = 'costs';

    public function getLabel(): string; // Продажи / Возвраты / Затраты
}
```

### `src/Marketplace/Enum/PipelineTrigger.php`

```php
enum PipelineTrigger: string
{
    case AUTO   = 'auto';
    case MANUAL = 'manual';

    public function getLabel(): string; // Автоматически / Вручную
}
```

### `src/Marketplace/Enum/MarketplaceCostOperationType.php`

```php
enum MarketplaceCostOperationType: string
{
    case CHARGE = 'charge';   // Начисление
    case STORNO = 'storno';   // Сторно

    public function getDisplayName(): string; // Начисление / Сторно
}
```
> Явная классификация операции затраты. Заменяет определение типа по знаку `amount`.

### `src/Marketplace/Enum/MarketplaceConnectionType.php`

```php
enum MarketplaceConnectionType: string
{
    case SELLER      = 'seller';      // Основное (Seller API: финансы, продажи, остатки)
    case PERFORMANCE = 'performance'; // Реклама (Performance API: OAuth2 Bearer)

    public function getDisplayName(): string; // Основное / Реклама (Performance)
}
```
> Тип подключения к маркетплейсу. У Ozon два независимых API: `api-seller.ozon.ru` (статический Client-Id + Api-Key) и `api-performance.ozon.ru` (OAuth2 client_id + client_secret). Позволяет одной компании иметь два подключения к одному маркетплейсу.

### Messenger routing — Marketplace (WB financial report day)

- `App\Marketplace\Message\SyncWbFinancialReportDayMessage` → `async_wb_finance` (воркер `messenger:consume async_wb_finance`, retry до 20 раз).

Назначение:
- загрузка WB financial report за один `businessDate` (date-based sync для initial / refresh_14d / missing сценариев).
- business date интерпретируется в timezone `Europe/Moscow` (дата WB-бизнеса, а не UTC).

Краткий pipeline:
- `WB API` → `MarketplaceRawDocument`;
- `MarketplaceRawDocument` → `ProcessDayReportMessage`;
- `ProcessDayReportMessage` → расчёт sales / returns / costs;
- после успешной обработки статуса дня фиксируется `FinancialReportSyncStatus::SUCCESS`.

Payload (только scalar):
- `companyId` — `string` UUID;
- `connectionId` — `string` UUID;
- `businessDate` — `string` в формате `YYYY-MM-DD`;
- `mode` — `string`, значение `FinancialReportSyncMode`;
- `forceRefresh` — `bool`.


Ограничения payload:
- message не содержит `apiKey`, `token`, `connection` entity или любые другие ORM-объекты.
- `empty day` (`FinancialReportSyncStatus::EMPTY`) не считается `missing day` и не должен попадать в missing-планирование.
- rate limit WB sync: не более **1 request/min** на пару `connection + endpoint`.

#### State entities

- `MarketplaceFinancialReportSyncStatus` — дневной статус синхронизации по ключу `companyId + connectionId + businessDate + reportType`.
- `MarketplaceFinancialReportSyncError` — append-only история ошибок по `syncStatusId`.
- `MarketplaceRawDocument` — raw JSON WB financial report; связь с дневным статусом через `rawDocumentId` в `MarketplaceFinancialReportSyncStatus`.
- `rawDocumentId` — последний загруженный документ дня, а не результат текущей попытки: `LOADING`, `QUEUED` и ошибки загрузки (`FAILED`, `FAILED_FINAL`, `AUTH_FAILED`, `CONFLICT`) его сохраняют. Ссылку снимают только `EMPTY` (WB ответил, что данных нет) и начало многостраничной перезаписи того же документа (`stagingRawDocumentId` совпал со ссылкой): тогда документ неполон. Результат обработки (`syncByRawPipelineResult`) не трогает статус загрузки — `QUEUED`, `LOADING`, `FAILED`, `AUTH_FAILED` и `FAILED_FINAL` от ответа WB (`MarketplaceBadRequestException`, `MarketplaceInvalidApiResponseException`): днём владеет попытка загрузки. `FAILED_FINAL` от pipeline и `CONFLICT` (документ дня ещё в обработке) финализация обновляет — переобработка лечит день. Запасной документ отчёта для статуса без ссылки не берётся, если он загружен до последнего пустого ответа WB (`last_empty_at`). `markLoading()` общий с Ozon-реализацией: там тоже сохраняются ссылка и `rowsHash`. Отчёт WB не считает строки документа, который перезаписывается страницами (`loading`), если статус вне `raw_loaded`/`processing`/`success`.

#### Status lifecycle

- `LOADING` — началась загрузка WB API.
- `EMPTY` — WB вернул пустой день; raw document не создаётся; missing-планирование этот день не включает.
- `RAW_LOADED` — raw document сохранён.
- `PROCESSING` — отправлен `ProcessDayReportMessage`.
- `SUCCESS` — обработка raw завершена успешно.
- `FAILED` — retryable-ошибка; день может попасть в missing/retry-due планирование.
- `FAILED_FINAL` — unrecoverable processing/API ошибка.
- `AUTH_FAILED` — ошибка авторизации WB API. Хендлер пишет `error` и завершает сообщение без исключения: без повтора, без очереди `failed`, одна карточка GlitchTip.
- `CONFLICT` — terminal-результат: in-flight raw блокирует запуск (`WbRawDocumentRefreshConflictException`) либо legacy reconcile. Частичная переобработка с сохранёнными linked rows этот статус не выставляет.

#### Восстановление зависших дней

Источник времени у всех порогов — `MarketplaceFinancialReportSyncStatus::updatedAt`; heartbeat'а нет. Зависший день возвращается в работу штатным `orchestrate` (cron раз в час): счётчик due-retry оркестратора и `findRetryDueDays()` используют один и тот же предикат — область гейта равна области repair.

| Состояние | Порог | Что делается |
|---|---|---|
| `QUEUED` без `next_retry_at` (потерян dispatch после claim), `LOADING` | `STUCK_RECLAIM_INTERVAL` = 2 ч | `claimForQueue()` → заново `SyncWbFinancialReportDayMessage` |
| `RAW_LOADED`, `PROCESSING` (потерян dispatch `ProcessDayReportMessage`, неполный fan-out трёх шагов, потеря Redis-очереди) | `PROCESSING_STUCK_RECLAIM_INTERVAL` = 6 ч | `reclaimStaleProcessing()` → заново `ProcessDayReportMessage` для **уже загруженного** raw-документа, `forceRefresh=false`; повторной загрузки из WB API нет |

`reclaimStaleProcessing()`: одна транзакция, тот же advisory-lock и `PESSIMISTIC_WRITE`, что у `claimForQueue()`; «зависло ли» проверяется под lock, захват = `markProcessing()` (свежий `updatedAt`), поэтому конкурирующий планировщик получает `null`. Если у дня нет raw-документа или режима — день возвращается в `QUEUED` и идёт обычным синком. `claimForQueue()` статусы `RAW_LOADED/PROCESSING` по-прежнему не отдаёт (его использует и Ozon realization со своей логикой). Каждый перехват пишет `warning` с компанией, датой, прежним статусом и возрастом.

Пределы механизма (осознанные, не дефекты):
- **Порог 6 ч — оценка, не замер.** Он заметно больше redelivery-окна Redis-транспорта (1 ч по умолчанию), но задержку шагов в `async_pipeline` (общий с `CloseMonthStage`, `RebuildPreliminary`, `ReprocessCosts`) никто не измерял. Heartbeat'а нет: если обработка дня идёт дольше порога, повторный `ProcessDayReportMessage` пересечётся с ещё идущей. Продажи/возвраты защищены уникальностью srid (шаг-дубль упадёт и пометит день `FAILED_FINAL`), затраты уникального ограничения не имеют, только прикладной дедуп — теоретически возможны дубли строк затрат. Перед массовым применением на проде стоит измерить фактическое время `processing` (read-only).
- **Скорость и очерёдность.** Восстановление идёт внутри обычного прогона `orchestrate` (раз в час): не более одного дня на подключение за прогон, и пока в окне есть день `QUEUED` с будущим `next_retry_at` (ожидание следующей страницы / 429), ветка due-retry в этом прогоне не выполняется — перехват откладывается на ближайший прогон после наступления срока (минуты), а не навсегда. То же ограничение уже действовало для `QUEUED/LOADING`.
- **`forceRefresh` не хранится в статусе**, поэтому повторная обработка идёт с `forceRefresh=false`: если день зависал после refresh (`refresh_14d`), существующие srid не перезаписываются, а исчезнувшие у WB строки не удаляются; день завершится `SUCCESS`, а ближайший refresh это выровняет.
- **Raw-документа нет** (удалён): `ProcessDayReportHandler` бросает `UnrecoverableMessageHandlingException`, статус остаётся `PROCESSING` со свежим `updatedAt`, и день будет перехватываться раз в 6 ч с сообщением в `failed` каждый раз — это видимо в `messenger:failed`.
- Если `dispatch` после commit упадёт (Redis недоступен), исключение выйдет из планировщика, а день повторно станет кандидатом через 6 ч (так же ведёт себя `claimAndDispatch` с порогом 2 ч).

#### Закрытие месяца: гейт целостности (R-04 / M-01)

Для затрат Ozon и WB проверка `costs_project` требует направление своей компании у подключения продавца при наличии сопоставленных затрат для проведения или уже привязанных строк. Она блокирует и оперативное, и финальное закрытие, в том числе до автоматического переоткрытия. Без направления регистр ОПиУ пропустил бы операции затрат.

Финальное закрытие этапа месяца не проходит, пока данные закрываемого периода неполны. Проверка ограничена компанией, маркетплейсом и периодом закрытия: ошибка за июнь не блокирует сентябрь, ошибка другой компании — тоже. Гейт только обнаруживает, ничего не повторяет, не переоткрывает и не меняет.

**Где.** `MonthClosePreflightAction` → проверка `report_days_ready` (оба этапа); предпроверку зовёт контроллер синхронно (пользователь видит причины) и `CloseMonthStageAction` повторно внутри транзакции под `MonthCloseAdvisoryLockQuery`. Логика — `MarketplacePeriodIntegrityChecker`, политика — `MonthCloseDayCoverageEvaluator` и методы `FinancialReportSyncStatus`.

**Политика статусов дня** (`FinancialReportSyncStatus`, `match` без default — новый case обязан получить решение, юнит-тест перечисляет все):

| Группа | Статусы | Для закрытия |
|---|---|---|
| готов (`isReadyForMonthClose`) | `success`, `empty` | допускается; `empty` — корректно полученный пустой отчёт |
| в процессе (`isInProgress`) | `queued`, `loading`, `raw_loaded`, `processing` | блокирует: закрытие не должно гоняться с обработкой |
| ошибка/конфликт (`isFailedOrInconsistent`) | `failed`, `failed_final`, `auth_failed`, `conflict` | блокирует |

Это не `canRetry`: `failed` retryable, но к закрытию не готов. Отсутствие строки статуса у ожидаемого дня блокирует (`missing`), а не считается успехом.

**Ожидаемые дни.** Дни закрываемого периода по «вчера» (МСК) по календарной модели WB-планировщика (`WbFinancialReportPeriodResolver`); сегодняшний и будущие дни не требуются, поэтому финальное закрытие ещё идущего месяца проверяет только уже завершённые дни. Подневная загрузка планируется с 1 января текущего года, поэтому период, начавшийся раньше (декабрь прошлого года, закрываемый в январе), проверяется только если по нему есть хотя бы одна строка статуса. Подневной модели нет — проверки нет — у Ozon/Yandex/Sber (у Ozon нет подневных статусов), для месяца без завершённых дней и для периода прошлых лет без статусов.

**Исключение для legacy.** День со статусом `failed` или без строки статуса не блокирует, если его покрывает завершённый документ `reportDetailByPeriod`, заканчивающийся не позже 14.05.2026 (`WbReportDayCoverageQuery::LEGACY_FORMAT_LAST_DAY`): до этой даты данные WB шли им, а `failed` подневного загрузчика за те даты — его 429 (на проде январь–апрель). `failed_final`, `auth_failed`, `conflict` и дни «в процессе» исключением не снимаются.

**Серьёзность.** Финальное закрытие — ошибка (блокирует). Оперативное (`preliminary`, cron 04:45) — предупреждение: оно по определению работает на неполных данных текущего месяца.

**Инвариант после привязки (M-01, только финальное закрытие).** После `markProcessed`, до закрытия этапа, источники этапа повторно запрашивают необработанные строки (`getUnprocessedEntries`); результат обязан быть пустым, иначе `RuntimeException` и откат всей транзакции (документ, привязки, этап), ретрай Messenger перечитает данные. Сырой `document_id IS NULL` не используется: часть строк законно остаётся без документа (затраты `include_in_pl = false`, продажи с нулевой суммой по маппингу, оперативный режим), а исключения заданы теми же запросами, что собирают документ. Перед коммитом дни проверяются ещё раз. Из инварианта исключены источники реализации Ozon (`ozon_realization*`): их выборка берёт строки «внутри периода», а привязка — только с точным совпадением периода, и на частичном периоде инвариант отменял бы закрытие навсегда; реализацию страхуют `ozon-realization-unapplied-check` и catch-up. В оперативном закрытии инварианта нет: документ пересобирается следующим прогоном, а откат из-за строки в миллисекундном окне шумел бы ошибкой в ночной пересборке.

**Пределы.**
- Остаточное окно между последней проверкой и коммитом — миллисекунды: гейт не берёт блокировки на подневные синки WB.
- Подневная готовность Ozon не проверяется (нет модели); для Ozon действует только инвариант после привязки.
- Гейт не ловит дрейф уже закрытых месяцев (строки, пришедшие после закрытия); для этого нужна отдельная read-only сверка.
- `CloseMonthStageHandler` по-прежнему гасит `DomainException` как warning; причины пользователь видит из синхронной предпроверки в контроллере.

#### Modes

- `daily` — вчерашний business day.
- `initial` — диапазон от start date до yesterday.
- `refresh14` — последние 14 дней, `forceRefresh=true`.
- `missing` — отсутствующие/retry-due дни; не трогает `EMPTY`/`SUCCESS`/in-flight.
- `manual` — ручной запуск.

#### Refresh / safe replace contract

- `forceRefresh=true` передаётся в `ProcessDayReportMessage`.
- Перед reprocess WB `sales_report` удаляются только generated rows без связанного `document`.
- Связанные с `document` rows текущего raw-документа сохраняются, а его незакреплённые generated rows пересоздаются.
- Частичная переобработка — успех: шаг `succeeded`, документ `COMPLETED`, день `SUCCESS`. `ProcessMarketplaceRawDocumentAction` возвращает `ProcessRawDocumentResult{processedRows, preservedLinkedRows}`; при `preservedLinkedRows > 0` пишется warning, а сводка переобработки отдаёт `partial_steps` и `linked_rows_preserved` (flash в UI, warning в CLI).
- Ошибкой частичная переобработка не считается: строки закрытого документа неизменяемы by design, повторный прогон дал бы тот же результат, поэтому гейт остаётся достижимо зелёным.
- Linked row чужого raw-документа с тем же external ID сохраняется и не влияет на текущий raw-документ.
- Автоматические режимы не планируют `CONFLICT` повторно; такой день (in-flight raw) доступен только через ручной force-refresh.

#### Planner rules

- Дни в `LOADING`/`PROCESSING` повторно не планируются.
- `daily` без force пропускает дни со статусами `SUCCESS`/`EMPTY`.
- `refresh14` планирует и `SUCCESS`, и `EMPTY` c `forceRefresh=true`.
- `missing` сначала выбирает retry-due дни в `FAILED`, затем отсутствующие дни, и ограничивается `maxDays`.

#### Command: `app:marketplace:wb-financial-reports:reconcile-legacy`

Назначение:
- one-time reconciliation legacy WB-данных в дневные `MarketplaceFinancialReportSyncStatus` без WB API-вызовов;
- заполняет статус только при наличии доказуемых данных (`raw` или generated rows), неизвестные дни оставляет `missing`;
- отсутствие строк **не** конвертируется в `EMPTY`.

Правила:
- не удаляет и не пересчитывает существующие записи;
- не перезаписывает существующие sync statuses;
- для `raw`-дней переносит `apiEndpoint` из raw, чтобы не искажать исторический источник;
- после reconciliation следующий шаг: `app:marketplace:wb-financial-reports:sync --mode=missing --max-days=10`.

#### Command: `app:marketplace:wb-financial-reports:sync`

Назначение:
- единая точка ручного/cron-планирования date-based WB financial report sync;
- команда только планирует задачи в Messenger и не делает прямых WB HTTP-вызовов.

Режимы:
- `all`, `initial`, `daily`, `refresh14`, `missing`.

Правила range/date опций:
- `--date` и `--from/--to` разрешены только для explicit mode (`initial`, `daily`, `refresh14`);
- `--mode=all` + `--date`/`--from`/`--to` запрещено;
- `--mode=missing` + `--date`/`--from`/`--to` запрещено, для missing используется `--max-days`.

Message/worker:
- Message: `App\Marketplace\Message\SyncWbFinancialReportDayMessage`;
- Worker: `App\Marketplace\Wildberries\MessageHandler\SyncWbFinancialReportDayHandler`.
- Пагинация `sales-reports/detailed` (и в `WbFinanceSalesReportClient`, и в Ingestion `WbFinanceReportClient`):
  после **каждой** непустой страницы — следующая с `rrdId` последней строки, через
  `wb_finance.rate_limit_interval_seconds`; конец отчёта дня — только 204 или `[]`, неполная страница
  концом не считается (документация WB). День с данными — минимум два запроса; в обработку
  (`ProcessDayReportMessage`) уходит один раз, после пустой страницы. В Ingestion пустая страница
  конца дня — сырьё `wb-sales-report-detailed:<день>:rrd-<последний rrdId>` с маркером `_ingestion_empty`.

### Диагностика производительности Marketplace M1

Подробно — `docs/architecture/marketplace-audit/09-m1-diagnostics.md`. Только замеры: сообщения, routing, raw, нормализация и финансы не меняются.

- **Флаг:** `MARKETPLACE_PERF_DIAGNOSTICS` (параметр `app.performance_diagnostics_enabled`, по умолчанию `0`; prod — `${MARKETPLACE_PERF_DIAGNOSTICS:-1}` в `x-php-env`). Читается при старте процесса — смена требует пересоздания PHP-контейнеров.
- **`App\Shared\Infrastructure\Performance\PerformanceRecorder`** — область замера на сообщение воркера (`MessengerPerformanceSubscriber`) или запуск `app:marketplace:*` (`ConsolePerformanceSubscriber`); этапы `PerformanceStage` копятся в памяти и пишутся одним событием на этап при закрытии области. API: `start()`, `add()`, `addElapsed()`, `measure()`, `setProvider()`. Вне области и с выключенным флагом — no-op. Ошибка записи не пробрасывается (одна строка в stderr через `error_log` на процесс).
- **Точки замеров:** `PerformanceObjectStorage` (декоратор `ObjectStorageInterface`), `MarketplaceFlushPerformanceListener` (Doctrine flush: raw → `storage_write/postgres`, строки учёта и Finance → `financial_posting`), Ozon/WB API-клиенты, загрузка raw в pipeline-обработчиках, классификация строк и вызовы процессоров в `ProcessMarketplaceRawDocumentAction`, `extract*` Ozon by-day, `MarketplaceCostCategoryResolver` и `MarketplaceCostPriceResolver` (`financial_mapping`).
- **Лог:** канал Monolog `performance` → `var/log/performance-<Y-m-d>.jsonl` (rotating_file, 14 файлов, том `site_var_log`), исключён из `main` и `console`.
- **Отчёт:** `app:marketplace:perf-report [--from --to --format=md|json --max-mb --max-events --skip-queues]` — read-only, в allowlist `codex-console` (без `--log-dir`); период ≤ 31 дня; живой снимок Redis-потоков (`MessengerQueueSnapshotQuery`: XLEN/XPENDING/XRANGE COUNT 1/ZCARD) и `failed` (`FailedTransportQuery`).

## Модуль MarketplaceAds

### `AdLoadJob` — поля

| Поле | Тип | Описание |
|---|---|---|
| `id` | `string` (UUID v7) | PK |
| `companyId` | `string` (UUID) | Неизменяем, без setter |
| `marketplace` | `MarketplaceType` | WB, Ozon |
| `dateFrom` / `dateTo` | `DateTimeImmutable` | Диапазон загрузки (нормализован до 00:00, включительно) |
| `totalDays` | `int` | Автосчёт из diff + 1 в конструкторе |
| `loadedDays` | `int` | Атомарный счётчик фактически загруженных дней (raw SQL `UPDATE ... SET loaded_days = loaded_days + :delta`, минуя UoW) |
| `chunksTotal` | `int` | Кол-во чанков по 62 дня, проставляется один раз в `LoadOzonAdStatisticsRangeHandler` |
| `status` | `AdLoadJobStatus` | `pending` / `running` / `completed` / `failed` |
| `failureReason` | `?string` | Причина FAILED |
| `startedAt` / `finishedAt` | `?DateTimeImmutable` | — |
| `createdAt` / `updatedAt` | `DateTimeImmutable` | — |

**Финализация job'а** выполняется через COUNT по `marketplace_ad_raw_documents`: per-document FAILED-статус `AdRawDocument` — источник правды. Отдельные диагностические счётчики `processed_days` / `failed_days` удалены как мёртвые.

### `AdChunkProgress` — поля

| Поле | Тип | Описание |
|---|---|---|
| `id` | `string` (UUID v7) | PK |
| `jobId` | `string` (UUID) | Ссылка на `AdLoadJob` |
| `dateFrom` / `dateTo` | `DateTimeImmutable` | Диапазон чанка (нормализован до 00:00) |
| `completedAt` | `DateTimeImmutable` | Время фиксации успеха |

**Уникальность:** `UniqueConstraint` по `(job_id, date_from, date_to)` — делает фиксацию чанка идемпотентной на уровне БД. При Messenger-retry `FetchOzonAdStatisticsHandler` тот же чанк упрётся в uq-нарушение и не приведёт к двойному инкременту `loadedDays`.

### `OzonAdPendingReport` — поля

Таблица `marketplace_ad_pending_reports`. Фиксирует каждый запрошенный у Ozon
Performance отчёт: UUID сохраняется ДО polling'а, что делает любой сбой
pipeline'а (timeout, рестарт worker'а, exception) видимым для диагностики и
даёт точку отталкивания для будущей resume-логики (задача 3).

| Поле | Тип | Описание |
|---|---|---|
| `id` | `string` (UUID v7) | PK |
| `companyId` | `string` (UUID) | Неизменяем, без setter |
| `ozonUuid` | `string` | UUID отчёта в Ozon Performance (`POST /api/client/statistics.UUID`). Уникален |
| `jobId` | `?string` (UUID) | Ссылка на `AdLoadJob`, если отчёт запрошен range-пайплайном; `null` для legacy `fetchAdStatistics()` |
| `dateFrom` / `dateTo` | `DateTimeImmutable` | Диапазон отчёта |
| `campaignIds` | `list<string>` | campaign IDs, отправленные в `POST /statistics` (jsonb) |
| `state` | `string` | Canonical state из {@see OzonAdPendingReportState} |
| `pollAttempts` | `int` | Счётчик итераций polling'а (обновляется raw DBAL) |
| `lastCheckedAt` | `?DateTimeImmutable` | Время последней итерации |
| `firstNonPendingAt` | `?DateTimeImmutable` | Первая итерация, на которой state сошёл с `NOT_STARTED`; фиксируется один раз (COALESCE-guard в Repository) |
| `finalizedAt` | `?DateTimeImmutable` | Выставляется один раз при `markFinalized`; guard против повторной терминализации |
| `nextPollAt` | `?DateTimeImmutable` | Плановое время следующего polling'а. `NULL` = «опросить немедленно на ближайшем тике cron-а». Используется poll-cron'ом с partial-индексом `idx_ad_pending_report_next_poll` (`WHERE finalized_at IS NULL`). Введено в step 2/5 async-poll redesign |
| `errorMessage` | `?string` | Диагностика для state=ERROR / ABANDONED |
| `requestedAt` | `DateTimeImmutable` | Время создания записи |
| `createdAt` / `updatedAt` | `DateTimeImmutable` | — |

**Уникальность:** `UniqueConstraint` по `ozon_uuid`. Индексы: `company_id`, `job_id`, `state`, partial `idx_ad_pending_report_next_poll` на `next_poll_at WHERE finalized_at IS NULL`.

### `AdScheduledBatch` — поля

Таблица `marketplace_ad_scheduled_batches` (см. миграция Task-11.1). План
последовательной обработки одного батча Ozon Performance (подмножество
кампаний ≤ 10, поддиапазон дат ≤ 62 дня) cron-командами Task-11.3+.

| Поле | Тип | Описание |
|---|---|---|
| `id` | `string` (UUID) | PK. Передаётся извне в конструктор (bulk-scheduler может генерировать серию ID заранее). |
| `jobId` | `string` (UUID) | Ссылка на `AdLoadJob` |
| `companyId` | `string` (UUID) | Неизменяем, без setter |
| `marketplace` | `string` | Дефолт `'ozon'`, на Task-11.2 других значений не ожидается |
| `campaignIds` | `list<string>` | JSONB с ID кампаний в батче |
| `dateFrom` / `dateTo` | `DateTimeImmutable` | Диапазон батча (нормализован до 00:00, включительно) |
| `batchIndex` | `int` | Порядковый номер батча в рамках job'а; входит в UNIQUE `(job_id, batch_index)` |
| `state` | `AdScheduledBatchState` | `PLANNED` / `IN_FLIGHT` / `OK` / `FAILED` / `ABANDONED` |
| `scheduledAt` | `DateTimeImmutable` | Когда батч готов к обработке (scheduler picks oldest) |
| `startedAt` / `finishedAt` | `?DateTimeImmutable` | Устанавливаются cron-командами при переходе `PLANNED → IN_FLIGHT → terminal` |
| `ozonUuid` | `?string` | UUID отчёта от POST `/api/client/statistics` |
| `storagePath` / `fileHash` / `fileSize` | `?string` / `?string` / `?int` | Итоговый CSV/ZIP на диске (аналогично `AdRawDocument.storagePath`) |
| `retryCount` | `int` | Счётчик попыток, по умолчанию 0 |
| `lastError` | `?string` | Диагностика последней неуспешной попытки |
| `createdAt` / `updatedAt` | `DateTimeImmutable` | — |

**Индексы:** partial `idx_asb_scheduler (scheduled_at) WHERE state='PLANNED'`, partial `idx_asb_poller (id) WHERE state='IN_FLIGHT'`, `idx_asb_job (job_id, state)`, UNIQUE `idx_asb_job_batch (job_id, batch_index)` — последний обеспечивает идемпотентность планирования.

**Repository (`AdScheduledBatchRepository`):**
- `findNextPlanned(): ?AdScheduledBatch` — native SQL `FOR UPDATE SKIP LOCKED`, порядок `scheduled_at ASC, batch_index ASC`, предикат `scheduled_at <= NOW()` (retry/backoff через `setScheduledAt()` в будущее не выбирается)
- `findAllInFlight(): list<AdScheduledBatch>` — порядок `started_at ASC`
- `findByJobId(string $jobId, string $companyId): list<AdScheduledBatch>` — IDOR-guard по `companyId`
- `findDownloadableByJobId(string $jobId, string $companyId): list<AdScheduledBatch>` — `storage_path IS NOT NULL` + IDOR-guard (вызывается из UI Task-11.8)
- `countStatesForJob(string $jobId, string $companyId): array<string,int>` — raw DBAL `GROUP BY state` + IDOR-guard
- `save(AdScheduledBatch $batch): void` — persist без flush (консистентно с `AdLoadJobRepository::save()`), вызывающий сам flush'ит в конце транзакции

Dead code на Task-11.2: Repository ещё никем не вызывается, будет использован в Task-11.3+ (planner / poster / poller / finalizer).

### `MarketplaceAdsFacade` (`src/MarketplaceAds/Facade/MarketplaceAdsFacade.php`)

```php
// Рекламные затраты, распределённые на листинг за одну дату.
// Каждый элемент = одна кампания, атрибутированная листингу по доле продаж.
// @return AdCostForListingDTO[]
getAdCostsForListingAndDate(
    string $companyId,
    string $listingId,
    \DateTimeImmutable $date,
): array

// Суммарные рекламные затраты компании за период.
// $marketplace = MarketplaceType::value ('wildberries', 'ozon') или null (все).
// $kind = Marketplace\Enum\AdSpendKind: CLICKS — всё, кроме служебной кампании оплаты за заказ
// Ozon (`search-promo`, OzonSearchPromoCampaign), PAY_PER_ORDER — только она, null — всё.
// Возвращает decimal-строку, например "4567.89"; "0" если данных нет.
getTotalAdCostForPeriod(
    string $companyId,
    \DateTimeImmutable $dateFrom,
    \DateTimeImmutable $dateTo,
    ?string $marketplace = null,
    ?AdSpendKind $kind = null,
): string

// РР с разрезом по листингам за период.
// Для построения строк отчётов с колонкой РР по листингу.
// Возвращает только attributed listingId (те, что есть в marketplace_ad_document_lines).
// Включает «висячие» listing_id без живого листинга — для согласованности с totals.
// Для totals (полная сумма за период) использовать getTotalAdCostForPeriod().
// $kind — как у getTotalAdCostForPeriod().
// @return array<string, string>  listingId => decimal-string adSpend
getAdSpendByListingForPeriod(
    string $companyId,
    \DateTimeImmutable $from,
    \DateTimeImmutable $to,
    ?string $marketplace = null,
    ?AdSpendKind $kind = null,
): array

// Оплата за заказ Ozon с привязкой к действующим листингам компании, с опциональным фильтром.
// estimated входит в linked и содержит расходы, распределённые по продажам.
// @return array{linked: float, estimated: float}
getOzonPayPerOrderAttribution(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to, ?array $listingIds = null): array
```

### Repository — ключевые методы MarketplaceAds

> Контракты репозиториев, используемых handler'ами Ozon Ads pipeline.
> Все методы — IDOR-safe: `company_id` в WHERE там, где применимо.

#### `AdLoadJobRepository` (`src/MarketplaceAds/Repository/AdLoadJobRepository.php`)

```php
// Загрузка с IDOR-проверкой по companyId
findByIdAndCompany(string $id, string $companyId): ?AdLoadJob

// Trusted-контекст (Messenger-хендлеры): ID сгенерирован внутри системы
find($id, $lockMode = null, $lockVersion = null): ?AdLoadJob

// Последние задания компании по маркетплейсу (DESC по createdAt)
// @return list<AdLoadJob>
findRecentByCompanyAndMarketplace(string $companyId, MarketplaceType $marketplace, int $limit = 20): array

// Последний активный (PENDING/RUNNING) job — гейт, чтобы не запускать второй параллельно
findLatestActiveJobByCompanyAndMarketplace(string $companyId, MarketplaceType $marketplace): ?AdLoadJob

// Активный job, чей диапазон включает дату — маппинг raw-документа → job
findActiveJobCoveringDate(string $companyId, MarketplaceType $marketplace, \DateTimeImmutable $date): ?AdLoadJob

// Атомарный UPDATE loaded_days = loaded_days + :delta (parallel-safe, минуя UoW).
// @return int число обновлённых строк (0 если jobId/companyId не совпал)
incrementLoadedDays(string $jobId, string $companyId, int $delta = 1): int

// Идемпотентные terminal-переходы (raw DBAL UPDATE с guard status IN pending/running)
markCompleted(string $jobId, string $companyId): int
markFailed(string $jobId, string $companyId, string $reason): int
```

#### `AdChunkProgressRepository` (`src/MarketplaceAds/Repository/AdChunkProgressRepository.php`)

```php
// Идемпотентная фиксация успеха чанка. true — фиксация прошла;
// false — чанк уже был помечен (Messenger retry) → caller должен пропустить
// инкремент счётчиков, иначе получим double-counting.
markChunkCompleted(
    string $jobId,
    string $companyId,
    \DateTimeImmutable $dateFrom,
    \DateTimeImmutable $dateTo,
): bool

// Кол-во зафиксированных чанков job'а — для сравнения с chunksTotal при финализации.
// IDOR-guard: проверяет принадлежность jobId компании через SELECT к marketplace_ad_load_jobs
// и кидает \DomainException при несоответствии.
countCompletedChunks(string $jobId, string $companyId): int
```

#### `AdRawDocumentRepository` (`src/MarketplaceAds/Repository/AdRawDocumentRepository.php`)

```php
// Загрузка с IDOR-проверкой
findByIdAndCompany(string $id, string $companyId): ?AdRawDocument

// Идемпотентный lookup дневного импорта. source_key уникален в пределах
// (company_id, marketplace); NULL сохраняет возможность нескольких Ozon raw
// за один день.
findBySourceKey(
    string $companyId,
    string $marketplace,
    string $sourceKey,
): ?AdRawDocument

// Идемпотентный переход DRAFT → FAILED через raw DBAL (минуя UoW).
// @return int 1 — успех, 0 — уже FAILED / не наш
markFailedWithReason(string $documentId, string $companyId, string $reason): int

// COUNT документов компании за период (опц. фильтр по статусу).
// Используется в финализации job'а: (total == processed + failed) → markCompleted.
countByCompanyMarketplaceAndDateRange(
    string $companyId,
    string $marketplace,
    \DateTimeImmutable $from,
    \DateTimeImmutable $to,
    ?AdRawDocumentStatus $statusFilter = null,
): int

// Документы компании за период (DESC по report_date).
// @return list<AdRawDocument>
findByCompanyMarketplaceAndDateRange(
    string $companyId,
    string $marketplace,
    \DateTimeImmutable $from,
    \DateTimeImmutable $to,
): array
```

#### `OzonAdPendingReportRepository` (`src/MarketplaceAds/Repository/OzonAdPendingReportRepository.php`)

```php
// Сохраняет запись о запрошенном отчёте (state = REQUESTED) + flush.
// flush() намеренно внутри — caller (OzonAdClient::requestStatistics()) не должен
// откладывать UoW: последующие шаги polling могут упасть, и без немедленного
// сохранения UUID потеряется.
// ВНИМАНИЕ: flush сбрасывает весь UoW — не держите грязные сущности в момент вызова.
create(
    string $companyId,
    string $ozonUuid,
    \DateTimeImmutable $dateFrom,
    \DateTimeImmutable $dateTo,
    array $campaignIds,
    ?string $jobId,
): OzonAdPendingReport

// Инкрементально обновляет state/lastCheckedAt/pollAttempts (raw DBAL, минуя UoW).
// firstNonPendingAt фиксируется через COALESCE — повторная передача не перезаписывает.
// companyId в WHERE — defense-in-depth против IDOR (ozon_uuid сам по себе уникален,
// но проверка company обязательна на каждой операции записи).
// @return int число обновлённых строк (0 — ozonUuid не найден в company)
updateState(
    string $companyId,
    string $ozonUuid,
    string $state,
    \DateTimeImmutable $lastCheckedAt,
    int $pollAttempts,
    ?\DateTimeImmutable $firstNonPendingAt = null,
): int

// Идемпотентный terminal-переход (state ∈ {OK, ERROR, ABANDONED}).
// Guard `finalized_at IS NULL` не даёт перезаписать уже финализированную запись
// (параллельный worker, пришедший позже к другому state, не стирает исходный).
// @return int число обновлённых строк (0 — uuid не найден / уже финализирован)
markFinalized(
    string $companyId,
    string $ozonUuid,
    string $state,
    ?string $errorMessage = null,
): int

// Загрузка с IDOR-проверкой
findByOzonUuid(string $companyId, string $ozonUuid): ?OzonAdPendingReport

// IDOR-safe lookup по PK + companyId. Используется async-download handler'ом
// (step 4 redesign): Messenger-payload несёт pending report ID + companyId.
findByIdAndCompany(string $id, string $companyId): ?OzonAdPendingReport

// Все in-flight (REQUESTED / NOT_STARTED / IN_PROGRESS) записи конкретного job'а.
// Для resume-логики (задача 3): Messenger-retry handler получает список UUID,
// по которым нужно продолжать polling вместо нового POST /statistics.
// @return list<OzonAdPendingReport>
findInFlightByJob(string $companyId, string $jobId): array

// Все in-flight (не финализированные) записи для company, ORDER BY requested_at ASC.
// "In-flight" = finalized_at IS NULL (единственный источник правды; фильтр по state
// намеренно не добавлен, чтобы не дублировать логику терминализации).
// Используется будущей poll-cron (шаг 3 redesign-плана) для bulk-запроса
// GET /api/client/statistics/list по всем активным UUID одной компании.
// companyId обязателен и валидируется Assert::uuid().
// @return list<OzonAdPendingReport>
findInFlightByCompany(string $companyId): array

// Счётчик in-flight pending reports (finalized_at IS NULL) конкретной company.
// Используется backpressure-гейтом в RequestOzonAdBatchHandler: если >= 3
// (Ozon жёсткий лимит «активных отчётов» на аккаунт) — POST не делается,
// сообщение откладывается на 60с. Raw DBAL COUNT, без hydration — вызывается
// на каждом сообщении и должен быть быстрым.
// companyId обязателен и валидируется Assert::uuid().
countInFlightByCompany(string $companyId): int

// Distinct companyIds с хотя бы одной in-flight записью, готовой к опросу:
// finalized_at IS NULL AND (next_poll_at IS NULL OR next_poll_at <= :now).
// next_poll_at IS NULL = «опросить на ближайшем тике» (legacy + fresh REQUESTED).
// Используется poll-cron'ом (OzonPollReportsCommand). Raw DBAL, без ORM-гидратации.
// @return list<string>
findCompanyIdsWithDueReports(\DateTimeImmutable $now): array

// Scheduling-only update: last_checked_at, next_poll_at, poll_attempts, updated_at.
// state / error_message / finalized_at не трогает. Guard `finalized_at IS NULL`
// + companyId в WHERE. Используется poll-cron'ом, когда Ozon ещё не отдал
// нового state, но тик надо зафиксировать и перепланировать.
// @return int число обновлённых строк (0 — uuid не найден / уже финализирован)
updateSchedule(
    string $companyId,
    string $ozonUuid,
    \DateTimeImmutable $lastCheckedAt,
    \DateTimeImmutable $nextPollAt,
    int $pollAttempts,
): int

// Обновляет state + scheduling одним UPDATE'ом (атомарно, без гонки с markFinalized).
// $nextPollAt=null — записывает NULL в БД (дальше по scheduling не опрашиваем).
// Отдельный метод от updateState(), чтобы не ломать старых вызывающих.
// @return int число обновлённых строк (0 — uuid не найден / уже финализирован)
updateStateWithSchedule(
    string $companyId,
    string $ozonUuid,
    string $state,
    \DateTimeImmutable $lastCheckedAt,
    ?\DateTimeImmutable $nextPollAt,
    int $pollAttempts,
    ?\DateTimeImmutable $firstNonPendingAt = null,
): int
```

#### `OzonAdClient::requestStatisticsOnly` (`src/MarketplaceAds/Infrastructure/Api/Ozon/OzonAdClient.php`)

```php
// Async-poll flow (step 5): только POST /statistics, без polling'а и без download'а.
// Выполняет resolveCredentials → token → listSkuCampaigns → filterCampaignsForDateRange →
// array_chunk(STATISTICS_BATCH_SIZE=10) → per-batch POST /statistics с персистом
// OzonAdPendingReport(state=REQUESTED, jobId=this job). matchResumableReport защищает
// от duplicate POST при Messenger-retry (окно RESUME_MAX_AGE_SECONDS=900s).
// nextPollAt остаётся NULL — poll-cron обрабатывает его как "polled on next tick".
// Downstream: poll-cron переводит state REQUESTED → OK; DownloadOzonAdReportHandler
// завершает ингест и диспатчит ProcessAdRawDocumentMessage.
// Используется FetchOzonAdStatisticsHandler вместо старого fetchAdStatisticsRange.
// @return list<string> UUID'ы, созданные или переиспользованные для текущего чанка
// @throws OzonPermanentApiException 403 / missing credentials
// @throws \InvalidArgumentException диапазон > 62 дней / from > to
// @throws \RuntimeException         прочие non-2xx / network / JSON-ошибки
requestStatisticsOnly(
    string $companyId,
    \DateTimeImmutable $dateFrom,
    \DateTimeImmutable $dateTo,
    ?string $jobId,
): array
```

#### `OzonAdClient::pollOneReport` (`src/MarketplaceAds/Infrastructure/Api/Ozon/OzonAdClient.php`)

```php
// Один GET /api/client/statistics/{uuid} — надёжный per-UUID poll. Возвращает
// uppercase state и сырой ответ (для диагностики / логирования). Ретраев нет —
// транспорт/5xx/timeouts бросаются наружу, caller ловит их per-UUID без
// прерывания итерации.
// v1.17: основной механизм polling'а вместо сломанного /statistics/list
// (инцидент 23.04.2026 — листинг возвращал total=0 при реальных OK отчётах).
// @return array{state: string, raw: array<string, mixed>}
// @throws OzonPermanentApiException 403 — нет Performance scope
// @throws \RuntimeException         прочие non-2xx / транспорт / JSON
pollOneReport(string $companyId, string $uuid): array
```

#### `OzonAdClient::listReportsForCompany` (`src/MarketplaceAds/Infrastructure/Api/Ozon/OzonAdClient.php`) — @deprecated v1.17

```php
// @deprecated Since v1.17: /statistics/list ненадёжен (инцидент 23.04.2026).
//             Используйте pollOneReport($companyId, $uuid).
//             Оставлен для возможного диагностического использования.
// Один HTTP-снимок Ozon Performance GET /api/client/statistics/list.
// Не спит, не ретраится по state — возвращает текущий map "UUID => raw state".
// @return array<string, string> UUID => state (raw Ozon)
// @throws OzonPermanentApiException 403 — нет Performance scope
// @throws \RuntimeException         прочие non-2xx / транспорт / JSON
listReportsForCompany(string $companyId): array
```

#### `OzonAdReportPoller` (`src/MarketplaceAds/Application/Service/OzonAdReportPoller.php`)

Per-company state machine для per-UUID polling'а (v1.17). `__invoke(companyId): PollResult`.

Вход: `companyId` (UUID). Выход: `PollResult { seen, updated, finalized, errors }`
(readonly DTO).

Контракт:
1. `findInFlightByCompany($companyId)` — если пусто, zero-result, Ozon не дёргается.
2. Для каждого in-flight row: `OzonAdClient::pollOneReport($companyId, $uuid)`.
    - любой `\Throwable` на одном UUID → `errors++`, остальные обрабатываются.
3. Per-row reconcile по state:
    - state ∈ {OK, READY} → `updateStateWithSchedule(OK, nextPollAt=null)`,
      ТОЛЬКО ЕСЛИ updatedRows > 0 — dispatch `DownloadOzonAdReportMessage` в
      `async_pipeline` (v1.16: защита от гонки с параллельной финализацией);
    - state ∈ {ERROR, CANCELLED, NOT_FOUND} → `markFinalized(ERROR, state в message)`;
    - non-terminal (NOT_STARTED / IN_PROGRESS / прочее) → `updateStateWithSchedule(mappedState, next backoff)`;
      неизвестные значения маппятся в IN_PROGRESS (продолжаем polling);
      затем overlay-check: если age ≥ MAX_AGE_BEFORE_ABANDON → `markFinalized(ABANDONED)`.

Backoff: `30 / 60 / 120 / 300 / 600 сек` по `poll_attempts` (1-based), clamp на 600.
MAX_AGE_BEFORE_ABANDON_SECONDS = 10 800 (3 часа, v1.15).

#### `OzonPollReportsCommand` (`app:marketplace-ads:ozon-poll-reports`)

```
app:marketplace-ads:ozon-poll-reports [--company-id=UUID] [--dry-run]
```

Оркестратор polling'а: `findCompanyIdsWithDueReports(now)` → для каждой
компании вызов `OzonAdReportPoller`. Per-company isolation: исключение одной
компании не валит остальных.

- `--dry-run` — не делает HTTP и не пишет в БД, только печатает "DRY company=… in_flight=…".
- `--company-id=UUID` — опрос одной компании (диагностика).
- Exit code: `FAILURE` если хоть у одной компании `errors > 0`, иначе `SUCCESS`.

**Cron** (с step 5): `*/2 * * * *` в `docker/cron/app.cron`. Тикает каждые 2 минуты,
за тик до N `GET /statistics/{uuid}` на активную компанию, где N = число in-flight
(ограничено backpressure v1.13 сверху 3). Итого ≤ 3×companies HTTP-calls за тик.
Median time REQUEST → OK detection ~60-180s.

#### `OzonAdClient::downloadAndConvertReport` (`src/MarketplaceAds/Infrastructure/Api/Ozon/OzonAdClient.php`)

```php
// Скачивает готовый (state=OK/READY) Ozon-отчёт по UUID и конвертирует CSV
// в структуру date => ['campaigns' => [...]] (совместимо с shape'ом
// fetchAdStatisticsRange()). НЕ опрашивает state и НЕ спит: предполагается,
// что caller (poll-cron → DownloadOzonAdReportHandler) уже знает, что отчёт
// готов. Один GET /statistics/{uuid} за свежей ссылкой + GET report + парсинг.
// 401 → один refresh-токен retry (withAuthRetry).
// namesById намеренно пустой: campaign_name приходит отдельной колонкой CSV;
// листинг кампаний стоит лишнего HTTP и не улучшает качество fallback'а.
// @param list<string> $campaignIds — только для логирования контекста
// @return array{downloads: list<OzonReportDownload>, resultByDate: array<string, array{campaigns: list<array{...}>}>}
// @throws OzonPermanentApiException 403 / missing credentials
// @throws \RuntimeException         не-готовый state / прочие non-2xx / network / JSON
downloadAndConvertReport(
    string $companyId,
    string $reportUuid,
    array $campaignIds = [],
): array
```

#### `DownloadOzonAdReportMessage` (`src/MarketplaceAds/Message/DownloadOzonAdReportMessage.php`)

Scalar-only Messenger-сообщение: `(companyId, pendingReportId)`. Диспатчится
`OzonAdReportPoller` при переходе pending-отчёта в state=OK/READY.
Routing: `async_pipeline` (retry 3× 5s/10s/20s).

#### `DownloadOzonAdReportHandler` (`src/MarketplaceAds/MessageHandler/DownloadOzonAdReportHandler.php`)

Async-обработчик `DownloadOzonAdReportMessage`. Завершает ингест готового
отчёта:
1. `pendingRepo->findByIdAndCompany(pendingReportId, companyId)` — IDOR-safe
   load; если null или `finalizedAt !== null` → идемпотентный no-op ACK.
2. `OzonAdClient::downloadAndConvertReport()` — скачивает CSV, конвертирует
   в date-keyed результат.
3. За каждый день результата — upsert `AdRawDocument` (новый → `save()`,
   существующий → `updatePayload()`).
4. Bronze: `StorageService::storeBytes()` один раз (один UUID = один физический
   файл), `setFileStorage()` на каждом документе.
5. `em->flush()` — персист + bronze metadata одним запросом.
6. `pendingRepo->markFinalized(OK)` — guard `finalized_at IS NULL` делает
   операцию идемпотентной.
7. `dispatch(ProcessAdRawDocumentMessage)` за каждый документ — строго ПОСЛЕ
   `flush()`, иначе per-document handler может не найти документ в БД.

Политика ошибок:
- `OzonPermanentApiException` (403, missing creds) → `markFinalized(ERROR)`
    + `UnrecoverableMessageHandlingException` (не ретраит).
- Прочие `\Throwable` (5xx, сеть) → rethrow, Messenger ретраит по
  `async_pipeline`-schedule.
- Not-found / already-finalized — не ошибки, ACK.

Zero-docs edge case (step 5): если отчёт приехал пустым (`resultByDate == []`)
и у pending есть `jobId`, handler напрямую вызывает `AdLoadJobFinalizer::tryFinalize`.
Без этого job с нулём документов навечно залип бы в RUNNING: per-document
ProcessAdRawDocumentHandler, который обычно триггерит финализацию, не запустится.
`tryFinalize` идемпотентен (считает processed vs total AdRawDocument), повторные
вызовы безопасны. Для не-пустых отчётов handler НЕ вызывает finalizer — это
ответственность `ProcessAdRawDocumentHandler` (единственный источник правды по
счётчикам).

Поток:
```
OzonAdReportPoller (state=OK)
  └─ dispatch DownloadOzonAdReportMessage ─→ async_pipeline
       └─ DownloadOzonAdReportHandler
            ├─ OzonAdClient::downloadAndConvertReport
            ├─ upsert AdRawDocument per day
            ├─ StorageService::storeBytes (bronze)
            ├─ em->flush
            ├─ pendingRepo->markFinalized(OK)
            ├─ dispatch ProcessAdRawDocumentMessage ─→ async_pipeline
            │    └─ ProcessAdRawDocumentHandler (fan-out per day)
            └─ [if zero docs AND pending.jobId !== null] AdLoadJobFinalizer::tryFinalize
```

#### Async-poll pipeline (step 5 redesign, 22.04.2026)

```
Cron OzonAdDailySyncCommand (04:30 daily) → DispatchOzonAdLoadAction
  ↓
LoadOzonAdStatisticsRangeMessage → LoadOzonAdStatisticsRangeHandler
  ↓ (split into ≤62-day chunks)
FetchOzonAdStatisticsMessage (async_ads) → FetchOzonAdStatisticsHandler
  ↓ prepareStatisticsBatches (credentials, campaigns, chunk into ≤10)
  ↓ dispatch one RequestOzonAdBatchMessage per batch
  ↓ markChunkCompleted, incrementLoadedDays
  ↓ [if no batches: AdLoadJobFinalizer::tryFinalize directly]
RequestOzonAdBatchMessage (async_ads) → RequestOzonAdBatchHandler
  ↓ OzonAdClient::requestOneBatch = matchResumableReport OR requestStatistics (POST /statistics)
  ↓ OzonAdPendingReport persisted (state=REQUESTED, nextPollAt=NULL)
[each worker exits in <1s; no intra-handler 429 storm; no 10-min sync block]

### Why one POST per message

Ozon Performance API: max 1 active /api/client/statistics per account.
Any 2nd concurrent request returns HTTP 429 «Превышен лимит активных
запросов (максимум 1)». With async_ads having a single worker and
FIFO Redis transport, dispatching one RequestOzonAdBatchMessage per
batch naturally serializes POSTs with zero intra-handler orchestration.
Previously FetchOzonAdStatisticsHandler called requestStatisticsOnly,
which looped N POSTs back-to-back and reliably hit 429 on the 2nd
batch for companies with >10 active SKU campaigns.

### Ozon rate limit — «max 1 active /statistics request per account»

Ozon measures rate limit by backend UUID-creation slot occupancy
(30–60s per POST), not by concurrent HTTP connections. A single
async_ads worker + FIFO Redis transport serializes our POSTs in
SEQUENCE but not in TIME — worker processes N messages in ~Ns total,
hitting 429 on batches 2..N.

`FetchOzonAdStatisticsHandler` spaces batches at dispatch:

    batch #i → DelayStamp(i × 90_000 ms)

So the worker picks up batch #0 immediately, sits idle, picks up
batch #1 at t=90s, etc. Ozon's slot is free by the time each POST
lands. For N batches, wall-time sync duration ≈ N × 90 seconds.

The `OzonRateLimitException` → reschedule path in
`RequestOzonAdBatchHandler` remains as a safety net: if external
activity on the same Ozon account coincides with our slot, or if
Ozon's slot occupancy exceeds 90s, a 429 is caught and the batch
reschedules with `DelayStamp(60_000)`. `OzonAdClient::authorizedRequest`
distinguishes HTTP 429 from other non-2xx responses and throws
`OzonRateLimitException` (extends `\RuntimeException`).
`RequestOzonAdBatchHandler` catches it and reschedules the same message
via `MessageBusInterface::dispatch(new Envelope($msg), [new DelayStamp(60_000)])`.
The current message is ACK'd (no Messenger retry consumed, no failure
transport).

`RequestOzonAdBatchMessage::$rateLimitAttempts` counts reschedules and
caps them at 10 per batch (10 minutes total per-batch wait). Exceeding
this marks the job failed via `AdLoadJobRepository::markFailed()` and
raises `UnrecoverableMessageHandlingException` — functionally equivalent
to the `OzonPermanentApiException` branch but with a different reason
string.

Параллельно cron */2 * * * *:
app:marketplace-ads:ozon-poll-reports → OzonPollReportsCommand → OzonAdReportPoller::__invoke($companyId)
  ↓ findInFlightByCompany [БД]
  ↓ for each pending_report:
  ↓   GET /statistics/{uuid}  (v1.17 per-UUID polling)
  ↓   if state=OK:    updateStateWithSchedule(OK) + dispatch DownloadOzonAdReportMessage
  ↓   if state=ERROR: markFinalized(ERROR)
  ↓   else:           updateStateWithSchedule(mappedState, nextPollAt)
  ↓   if age>=3h:     markFinalized(ABANDONED)
on state=OK:
  DownloadOzonAdReportMessage (async_pipeline) → DownloadOzonAdReportHandler
    ↓ OzonAdClient::downloadAndConvertReport → CSV → OzonAdRawDataParser (nested-format)
    ↓ upsert AdRawDocument per day + bronze + markFinalized(OK)
    ├─ ProcessAdRawDocumentMessage (async_pipeline) → ProcessAdRawDocumentHandler
    │    ↓ creates AdDocument + AdDocumentLine → AdLoadJobFinalizer.tryFinalize → COMPLETED
    └─ [zero-docs] AdLoadJobFinalizer.tryFinalize → COMPLETED (no fan-out)
```

`OzonAdClient::pollReport()`, `matchResumableReport()`, `POLL_MAX_ATTEMPTS`,
`POLL_INTERVAL_SECONDS`, `POLL_NOT_STARTED_MAX_SECONDS`, `RESUME_MAX_AGE_SECONDS`,
`OzonStatisticsQueueFullException`, `OzonAdClient::fetchAdStatisticsRange()`,
`OzonAdClient::requestStatisticsOnly()` остаются в коде как dead-but-preserved
до отдельного cleanup-PR в ~2 недели после стабилизации step 5 / rate-limit fix.

#### `AdRawDocument.raw_payload` — поддерживаемые формы

`OzonAdRawDataParser` принимает две формы и возвращает одинаковый список `AdRawEntry`:

- **flat** (legacy — `LoadAdDataCommand`, `ReprocessAdDataCommand`,
  pre-step-4 writers, raw-документы, уже сохранённые в БД до шага 4):
  ```json
  {"rows":[{"campaign_id":"…","campaign_name":"…","sku":"…","spend":"…","views":0,"clicks":0}]}
  ```
- **nested** (current — `DownloadOzonAdReportHandler` после шага 4 async-poll редизайна):
  ```json
  {"campaigns":[{"campaign_id":"…","campaign_name":"…","rows":[{"sku":"…","spend":"…","views":0,"clicks":0}]}]}
  ```

Парсер диспатчится по наличию ключа `campaigns`; для nested-формы поля
`campaign_id` / `campaign_name` пробрасываются из родительского объекта
в каждую row перед общей агрегацией — downstream-код (`ProcessAdRawDocumentAction`)
не знает, какая форма была на входе.

`WildberriesAdRawDataParser` принимает только версионированный дневной payload:

```json
{
  "schema": "wb-ad-daily-spend-v1",
  "expenses": [{"advertId": "1", "updSum": "100.00", "campName": "Campaign"}],
  "statistics": [{"advertId": "1", "days": [{"apps": [{"nms": [{"nmId": "2", "sum": "90.00"}]}]}]}]
}
```

Финансовый источник — `expenses[].updSum` из `GET /adv/v1/upd`.
`statistics[].days[].apps[].nms[].sum` из `GET /adv/v3/fullstats` используется
только как вес распределения по `nmId`; campaign/day/app totals не суммируются,
чтобы не задвоить аналитику. Расчёт выполняется без `float`; остаток копеек
добавляется SKU с максимальным весом. Если положительных весов нет, вся сумма
сохраняется как `parentSku=__unallocated__` без `AdDocumentLine`.

Для WB неизвестный в каталоге `nmId` всё равно создаёт `AdDocument`, поэтому
полный рекламный расход остаётся в totals. `AdDocumentLine` не создаётся, а
`AdRawDocument` остаётся в `DRAFT` до исправления маппинга. Намеренный
`__unallocated__` считается успешно обработанным и не требует листинга.

#### Ozon: оплата за заказ по SKU

`app:marketplace-ads:ozon-search-promo:sync [--company-id=] [--from= --to=]` (cron 08:30, lock) —
после загрузки Ingestion (07:25) переносит отчёты Ozon Performance по заказам продвижения в поиске в
рекламную статистику всех компаний с активным Ozon Performance. Без дат — месяц вчерашнего дня
(МСК) по вчера; 1-го числа — весь прошлый месяц.

```text
IngestionFacade::getOzonSearchPromoOrders()
  -> AdRawDocument(OZON, sourceKey=ozon-search-promo:<date>, nested payload:
     campaign_id=search-promo «Оплата за заказ», rows: sku (заказанный), promoted_sku, spend)
  -> ProcessAdRawDocumentAction (SKU -> листинг; неизвестный SKU — AdDocument без строки, DRAFT)
```

- Расход — на заказанный SKU (решение Владельца 11.11.2026); продвигаемый SKU — только в payload.
- Повтор: неизменённый PROCESSED-день пропускается, изменённый перезаписывается; день без строк
  при существующем документе — пустой payload, документы дня удаляются.
- Вид расхода (`Marketplace\Enum\AdSpendKind`) — по `campaign_id`, без отдельной колонки
  (`OzonSearchPromoCampaign::campaignCondition()`).
- CPC-конвейер Ozon эти документы не видит: `AdRawDocumentRepository::findByMarketplaceAndDate()` и
  `countByCompanyMarketplaceAndDateRange()` исключают `source_key LIKE 'ozon-search-promo:%'`,
  `ReconcileMarketplaceAdsCommand` считает только клики.
- Сроки дня D: отчёт в Ingestion D+1 ~07:55, статистика D+1 08:30, начисление тип 54 — D+2 04:00.

**Все товары (ALL_SKU_PROMO).** Та же команда и тот же Action (`$allSku`) по отдельному отчёту Ozon
`statistics/all_sku_promo/orders/generate` (заказ, SKU, расход; сумма = `expense` кампании = начисление
тип 54): source_key `ozon-search-promo:all-sku:<date>`, кампания `all-sku-promo`.
`AdSpendKind::PAY_PER_ORDER` включает обе служебные кампании. Ingestion грузит оба отчёта ресурсом
`ozon_performance_search_promo_statistics`; кампании ALL_SKU_PROMO отбираются из списка без фильтра
`advObjectType` — на фильтр Ozon отвечает 500.

#### Wildberries daily ad spend orchestration

`app:marketplace-ads:wb-daily-spend` is a locked, cron-driven command. By
default it loads yesterday in `Europe/Moscow`; `--date=Y-m-d` supports an
idempotent completed-day rerun, with optional company/connection UUID filters.

For every active WB SELLER connection:

```text
WildberriesAdClient
  -> GET /adv/v1/upd
  -> GET /adv/v3/fullstats (campaign IDs from upd, chunks <= 50, 20 s spacing)
  -> AdRawDocument(sourceKey=wb-ad-spend:<connectionId>:<date>)
  -> ProcessAdRawDocumentAction
  -> when persisted unmappedCount > 0:
       MarketplaceFacade::refreshWbListingCatalog once
       -> ProcessAdRawDocumentAction once for the same raw document
  -> AdDocument + attributed AdDocumentLine
```

The raw response is flushed before projection. A parser/projection failure
therefore leaves recoverable `DRAFT` bronze data. One connection failure does
not stop sibling connections; the command returns a non-zero exit code if any
connection failed. Live reruns, migration application, and cron activation are
Production Gate actions.

Catalog recovery is driven by the persisted reconciliation result, not by a
generic `DRAFT` status. It never refetches `/upd` or `/fullstats`. A failed
catalog refresh preserves the first projection; a successful refresh performs
exactly one idempotent reprojection and exposes its outcome in the load result.

Each individual Promotion API request has at most three total attempts for
HTTP 429/5xx. `Retry-After` supports integer seconds and HTTP-date; absent or
invalid values use a 2/4-second backoff. A supplied delay above 120 seconds
fails immediately instead of blocking cron. Authentication and other 4xx
responses are not retried.

After projection, `WbAdSpendReconciliationQuery` compares the `/upd`-derived
source total with persisted `AdDocument` and `AdDocumentLine` aggregates. It
also separates intentional `__unallocated__` expense from real `nmId`
documents without a line. A mismatch resets the raw document to `DRAFT` and
fails that connection; all comparisons use `Money` in RUB minor units.

### Query — MarketplaceAds

> Read-model агрегаты на DBAL (минуя ORM hydration). Используются напрямую из
> Controllers и не через Facade — это внутренний read-слой модуля.

#### `WbAdSpendReconciliationQuery` (`src/MarketplaceAds/Infrastructure/Query/WbAdSpendReconciliationQuery.php`)

```php
// Tenant-scoped persisted reconciliation for one WB raw document.
// Returns Money totals for AdDocument, AdDocumentLine, all documents without
// lines, intentional __unallocated__, and real unmapped nmId, plus unmapped count.
get(string $companyId, string $rawDocumentId): WbAdSpendReconciliation
```

Exact invariants:

```text
/upd source total = AdDocument total
AdDocument total = AdDocumentLine total + documents-without-lines total
documents-without-lines total = __unallocated__ total + unmapped-nmId total
/upd-derived __unallocated__ total = persisted __unallocated__ total
```

An `__unallocated__` document with any `AdDocumentLine` fails reconciliation
by design. The normal projection never creates such a line.

#### `AdEfficiencyQuery` (`src/MarketplaceAds/Infrastructure/Query/AdEfficiencyQuery.php`)

```php
// Страница отчёта «Эффективность рекламы»: SKU × выручка × рекламные затраты × ДРР %.
// Читает marketplace_sales + marketplace_ad_document_lines/marketplace_ad_documents +
// marketplace_listings. Валидация входа (page/pageSize/sortBy/sortDir) внутри метода.
// $sortBy whitelist: 'sku' | 'title' | 'revenue' | 'adSpend' | 'drrPercent' (fallback 'revenue').
// $sortDir: 'asc' | 'desc' (fallback 'desc').
// Денежные значения наружу — decimal-строки (bcmath-compatible).
getPage(
    string $companyId,
    \DateTimeImmutable $from,
    \DateTimeImmutable $to,
    ?string $marketplace,
    int $page,
    int $pageSize,
    string $sortBy = 'revenue',
    string $sortDir = 'desc',
): AdEfficiencyPageDTO
```

**DTO:**
- `AdEfficiencyItemDTO` (`src/MarketplaceAds/Application/DTO/AdEfficiencyItemDTO.php`) —
  строка таблицы: `listingId`, `sku`, `?title`, `marketplace`, `revenue`, `adSpend`, `?drrPercent`.
  `drrPercent = null`, когда `revenue = 0`.
- `AdEfficiencyPageDTO` (`src/MarketplaceAds/Application/DTO/AdEfficiencyPageDTO.php`) —
  `items: list<AdEfficiencyItemDTO>`, `total`, `page`, `pageSize`, `totalRevenue`, `totalAdSpend`,
  `?totalDrrPercent`. Totals считаются по ВСЕМУ набору листингов, не только по странице.
  `totalAdSpend` включает non-attributed РР (висячие `listing_id` в `ad_document_lines` без
  живого листинга в `marketplace_listings`) — для согласованности с
  `/marketplace-analytics/unit-extended` totals (тот считает через
  `MarketplaceAdsFacade::getTotalAdCostForPeriod()`). Сами «висячие» listing_id в `items` не
  появляются — для них нет видимой строки.

#### `AdSpendByListingQuery` (`src/MarketplaceAds/Infrastructure/Query/AdSpendByListingQuery.php`)

```php
// РР с разрезом по листингам за период. Используется через MarketplaceAdsFacade
// (getAdSpendByListingForPeriod) для построения строк отчётов другими модулями.
// Семантически = CTE ads_agg из AdEfficiencyQuery, вынесенный в отдельный read-only query.
// В отличие от AdEfficiencyQuery НЕ фильтрует по существованию листинга в marketplace_listings —
// «висячие» listing_id попадают в выдачу (критично для согласованности totals на потребителях).
// Денежные значения наружу — decimal-строки (bcmath-compatible).
// @return array<string, string>  listingId => decimal-string adSpend
getByListingForPeriod(
    string $companyId,
    \DateTimeImmutable $from,
    \DateTimeImmutable $to,
    ?string $marketplace = null,
): array
```

### `src/MarketplaceAds/Enum/AdRawDocumentStatus.php`

```php
enum AdRawDocumentStatus: string
{
    case DRAFT     = 'draft';
    case PROCESSED = 'processed';
    case FAILED    = 'failed';

    public function getLabel(): string;   // Черновик / Обработан / Ошибка
    public function isDraft(): bool;      // true для DRAFT
    public function isTerminal(): bool;   // true для PROCESSED, FAILED
}
```

### `src/MarketplaceAds/Enum/AdLoadJobStatus.php`

```php
enum AdLoadJobStatus: string
{
    case PENDING   = 'pending';
    case RUNNING   = 'running';
    case COMPLETED = 'completed';
    case FAILED    = 'failed';
    case PARTIAL_SUCCESS = 'partial_success'; // часть батчей OK, часть FAILED/ABANDONED; ставит финализатор cron-пайплайна

    public function isTerminal(): bool; // true для COMPLETED, FAILED, PARTIAL_SUCCESS
}
```

### `src/MarketplaceAds/Enum/OzonAdPendingReportState.php`

```php
// Canonical state для записей marketplace_ad_pending_reports.
// Реализовано как final class с константами, а не PHP enum: исходные raw-значения
// Ozon API (NOT_STARTED / IN_PROGRESS / OK / READY / ERROR / CANCELLED / NOT_FOUND)
// приходят в state как есть, и clean-mapping «raw → canonical» выполняется в
// OzonAdClient::pollReport(). Canonical набор:
final class OzonAdPendingReportState
{
    public const REQUESTED   = 'REQUESTED';
    public const NOT_STARTED = 'NOT_STARTED';
    public const IN_PROGRESS = 'IN_PROGRESS';
    public const OK          = 'OK';
    public const ERROR       = 'ERROR';
    public const ABANDONED   = 'ABANDONED';

    // Состояния, в которых запись ещё не финализирована (finalized_at IS NULL).
    public const IN_FLIGHT_STATES = ['REQUESTED', 'NOT_STARTED', 'IN_PROGRESS'];

    // Терминальные: markFinalized() принимает только эти.
    public const TERMINAL_STATES = ['OK', 'ERROR', 'ABANDONED'];

    public static function isTerminal(string $state): bool;
}
```

> **Остальные Enum** (ProductStatus, TransactionType, MarketplaceType и др.) добавлять сюда по мере реализации.
> Не угадывать значения — спрашивать или смотреть в исходниках.

### Exceptions — MarketplaceAds

#### `src/MarketplaceAds/Infrastructure/Api/Ozon/OzonPermanentApiException.php`

Permanent-ошибка Ozon API (403, missing credentials, отсутствие scope «Продвижение»).
Бросается из `OzonAdClient`, ловится в `FetchOzonAdStatisticsHandler` →
`markFailed` + `UnrecoverableMessageHandlingException`. Messenger не ретраит.

#### `src/MarketplaceAds/Exception/OzonStatisticsQueueFullException.php`

```php
final class OzonStatisticsQueueFullException extends \RuntimeException
{
    public function __construct(string $reportUuid, int $waitedSeconds);
    public function getReportUuid(): string;
    public function getWaitedSeconds(): int;
}
```
> Ozon Performance API перегружен: отчёт застрял в `NOT_STARTED` дольше 5 минут
> (`OzonAdClient::POLL_NOT_STARTED_MAX_SECONDS`). Отдельный тип от
> `OzonPermanentApiException`, потому что причина временная — стоит повторить
> загрузку вручную позже (как правило, на следующий день). `FetchOzonAdStatisticsHandler`
> ловит, маркирует job failed с понятным пользовательским сообщением и оборачивает
> в `UnrecoverableMessageHandlingException`, чтобы Messenger не ретраил в пределах
> минут — ретрай имеет смысл только после нормализации очереди Ozon.

## Модуль MarketplaceAnalytics

У таблицы Unit Extended, виджетов и Excel единый фильтр `self_buyouts`. С правом SELF_BUYOUTS_READ по умолчанию включён управленческий вид (1), 0 или отсутствие права сохраняет исходные поля и суммы. Корректировки `directSelfBuyouts` применяются до ABC, тегов и поиска. В расходах учитывается ровно один раз `buyoutExpense`. Состав по `UnitBuyouts::expenseParts()` равен `buyoutFee` + `buyoutLoss`. Оплата, комиссия, логистика, эквайринг и НДС самовыкупа справочные. В `allCostsBreakdown` — группа «Самовыкупы · Расходы», в Excel — колонки. `buyoutGoodsReturn` — часть расхода с целью «Возврат товара»; `promotion` — реклама плюс расход без неё, `promotionDrr` — процент от органической выручки до возвратов. Общие расходы без изменений.

### `UnitEconomyCostMapping` — поля

| Поле | Тип | Описание |
|---|---|---|
| `id` | `string` (UUID v7) | PK |
| `companyId` | `string` (UUID) | Неизменяем, без setter |
| `marketplace` | `MarketplaceType` | WB, Ozon и др. |
| `unitEconomyCostType` | `UnitEconomyCostType` | Статья юнит-экономики (11 фиксированных) |
| `costCategoryId` | `string` (UUID) | ID категории затрат МП (из `marketplace_cost_categories`) |
| `costCategoryName` | `string` | Название для отображения |
| `createdAt` | `DateTimeImmutable` | — |
| `updatedAt` | `DateTimeImmutable` | — |

**Логика:** одна категория МП → одна статья (UniqueConstraint по `companyId + marketplace + costCategoryId`).
Одна статья ← несколько категорий МП.
Удалено: `isSystem`, `costCategoryCode`.

### `MarketplaceAnalyticsFacade` (`src/MarketplaceAnalytics/Facade/MarketplaceAnalyticsFacade.php`)

```php
// Юнит-экономика по листингам за период
// @return ListingUnitEconomics[]
getUnitEconomics(string $companyId, AnalysisPeriod $period, ?string $marketplace): array

// Сводка по портфелю за период
getPortfolioSummary(string $companyId, AnalysisPeriod $period, ?string $marketplace): PortfolioSummary

// Запросить async пересчёт снапшотов за период, возвращает jobId
requestRecalc(string $companyId, AnalysisPeriod $period): string

// Синхронно пересчитать дневные снапшоты заданных листингов в пределах периода.
// Публичная cross-module точка для каскадов после изменения себестоимости.
// @param list<string> $listingIds
recalculateSnapshotsForListings(string $companyId, array $listingIds, \DateTimeImmutable $dateFrom, \DateTimeImmutable $dateTo, string $marketplace): void

// Создать маппинг категории затрат МП → статья юнит-экономики
// Выбрасывает DomainException если маппинг для данной категории уже существует
addCostMapping(string $companyId, string $marketplace, UnitEconomyCostType $unitEconomyCostType, string $costCategoryId, string $costCategoryName): UnitEconomyCostMapping

// Удалить маппинг
// Выбрасывает DomainException если маппинг не найден
deleteCostMapping(string $companyId, string $mappingId): void

// Переназначить статью юнит-экономики для маппинга (API только, UI кнопки нет)
// Выбрасывает DomainException если маппинг не найден
remapCostMapping(string $companyId, string $mappingId, UnitEconomyCostType $newType): UnitEconomyCostMapping
```

### `src/MarketplaceAnalytics/Enum/UnitEconomyCostType.php`

```php
enum UnitEconomyCostType: string
{
    case LOGISTICS_TO         = 'logistics_to';
    case LOGISTICS_BACK       = 'logistics_back';
    case STORAGE              = 'storage';
    case ADVERTISING_CPC      = 'advertising_cpc';
    case ADVERTISING_OTHER    = 'advertising_other';
    case ADVERTISING_EXTERNAL = 'advertising_external';
    case COMMISSION           = 'commission';
    case ACQUIRING            = 'acquiring';   // Эквайринг
    case PENALTIES            = 'penalties';   // Штрафы
    case ACCEPTANCE           = 'acceptance';  // Приемка
    case OTHER                = 'other';

    public function getLabel(): string; // человекочитаемое название
    public function isAdvertising(): bool; // true для ADVERTISING_CPC, ADVERTISING_OTHER, ADVERTISING_EXTERNAL
}
```

### `src/MarketplaceAnalytics/Enum/DataQualityFlag.php`

```php
enum DataQualityFlag: string
{
    case COST_PRICE_MISSING = 'cost_price_missing';
    case API_ADVERTISING_MISSING = 'api_advertising_missing';
    case API_STORAGE_MISSING = 'api_storage_missing';
    case API_ORDERS_MISSING = 'api_orders_missing';
    case DATA_DELAYED = 'data_delayed';
}
```

### `src/MarketplaceAnalytics/Enum/SnapshotRecalcScope.php`

```php
enum SnapshotRecalcScope: string
{
    case SINGLE_DAY = 'single_day';
    case DATE_RANGE = 'date_range';
}
```

### `src/MarketplaceAnalytics/Enum/TurnoverBucket.php`

```php
enum TurnoverBucket: string
{
    case Fast = 'fast';        // дней запаса < 30
    case Medium = 'medium';    // 30 ≤ d < 60
    case Slow = 'slow';        // 60 ≤ d ≤ 90
    case Frozen = 'frozen';    // d > 90
    case NoSales = 'no_sales'; // продаж за период нет при остатке > 0

    public static function fromDaysOfCover(?int $days): self; // null → NoSales
    public function label(): string;    // «до 30 дней» … «нет продаж»
    public function isFrozen(): bool;   // Frozen и NoSales — «заморожено»
}
```
`Domain\Service\StockTurnoverPolicy::measure(int $stockQty, int $salesQty, int $periodDays): TurnoverMeasure`
— `salesPerDay = round(salesQty / periodDays, 2)`, `daysOfCover = intdiv(stockQty × periodDays, salesQty)`
(целочисленно, чтобы граница ровно в 30/60/90 не зависела от float), `null` при нуле продаж.

### `StockTurnoverQuery` (`src/MarketplaceAnalytics/Infrastructure/Query/StockTurnoverQuery.php`)

Отчёт «Оборачиваемость» (`GET /inventory/stock-turnover`): где заморожены деньги.
`execute(StockTurnoverFilter): StockTurnoverReport`, без SQL — только Facade:

- остатки: `InventoryFacade::getStockQtyByListingOnReportDate(companyId, date, source, scheme)`
  (статус «на складе», FBO + FBS либо одна схема; устаревший источник — в `staleSources`);
- продажи: `MarketplaceFacade::getSalesAggregatesByListing()` за окно `[date − (period − 1), date]`,
  `period ∈ {30, 60, 90}`; возвраты не вычитаются;
- себестоимость: `MarketplaceFacade::getCostPricesForListingsOnDate()` (listing cost price на дату,
  как в юнит-экономике; нулевая цена = «без себестоимости»);
- теги: `ListingTagFacade::listingIdsByTags(companyId, tagIds, false)` — пересечение со строками.

`StockTurnoverFilter(companyId, date, periodDays, ?source, ?FulfillmentScheme scheme, ?TurnoverBucket bucket, tagIds)`.
Строка `StockTurnoverRow` — листинг с остатком `> 0` (`(int) round`): `title`, `sku`, `supplierSku`, `size`
(из `ListingMetaDTO::size`, `null` при `UNKNOWN` — размеры WB иначе неразличимы), `stockQty`, `salesQty`,
`salesPerDay`, `daysOfCover`, `costPrice`, `stockValue = stockQty × costPrice` (scale 2, `null` без цены),
`bucket`. Сортировка — `stockValue` DESC, без себестоимости — в конце, внутри группы по названию.
`StockTurnoverSummary` считается **до** фильтра корзины по всем строкам фильтра: `totalValue`,
`frozenValue` (Frozen + NoSales), `frozenShare` (%, `null` при нуле), `valueByBucket` (все пять
корзин), `listingsWithoutCostPrice` / `qtyWithoutCostPrice` (в деньги не входят),
`listingsTotal`, `snapshotDateBySource`, `staleSources`. Листинг с продажами без остатка в отчёт
не попадает. Листинг без меты (удалён) остаётся со `sku = '—'`.

Страница: `StockTurnoverIndexController` (`GET /inventory/stock-turnover`,
`inventory_stock_turnover_index`, `ROLE_COMPANY_USER`), вкладка «Оборачиваемость» после «Остатки»
в `templates/inventory/layout.html.twig` («Товары и остатки»); контроллер остаётся в MarketplaceAnalytics,
как страницы Marketplace в том же layout. Параметры разбирает `Application/StockTurnoverFilterParser::parse(Request, companyId)`
(общий для страницы и экспорта): невалидное значение → умолчание (`period` 30, `source`/`scheme`/`bucket`
все, `date` сегодня — будущее тоже, `tags[]` только валидные UUID). Отчёт строится в памяти, страница —
Pagerfanta `ArrayAdapter` по 50 строк; сводка и баннер «Остатки: … на дату / устарели» — по всем строкам.
Экспорт: `StockTurnoverExportController` (`GET /inventory/stock-turnover/export.xlsx`,
`inventory_stock_turnover_export`, тот же парсер, `ReportsApiRateLimiter` → 429) отдаёт
`StreamedResponse` `stock-turnover-<date>-<period>d.xlsx`; `Infrastructure/Export/StockTurnoverXlsxExporter::export(StockTurnoverReport, outputPath)`
— лист «Оборачиваемость» (строки) и лист «Сводка» (та же сводка до фильтра корзины).

## Модуль MarketplaceEconomics

### MarketplaceEconomics: витрина экономики SKU

Четвёртый модуль нового контура (`docs/tasks/marketplace-profit-pipeline/DATA.md` §4; этап 5).

**Устав.** Причина изменений — показатели и отчёты экономики SKU. Модуль строит витрину кабинет × день ×
листинг × показатель из канона и считает уровни каскада. В модуле не должно быть: правил каналов
(переводчики), исходных фактов, статей ОПиУ, обращений к провайдерам, правок легаси. Зависимости —
только фасады `MarketplaceOperations` (канон), `Marketplace` (себестоимость на дату), `MarketplaceAds`
(доли рекламы SKU — временно, до этапа 6), `Inventory` (остатки), `Company` (налоговый профиль —
ставка НДС) (гейт
`ModuleBoundaryRules::test_marketplace_economics_reads_canon_only`). Легаси-экран
`/marketplace-analytics/unit-extended` читает прямые корректировки через фасад в управленческом виде.

| Таблица | Что | Ключ |
|---|---|---|
| `me_day_line` | строка витрины: `listing_id` (пусто — без SKU), `measure` (вид канона или `cost_price` / `cost_price_return` / `ads_allocated` / `storage_share` / `overhead_share`), `level` (`revenue` / `cost_price` / `md1` / `md2` / `overhead` / `info`), `amount_minor`, `quantity`, `allocation_key` | `id`; индекс `(company_id, operation_date)` |
| `me_weekly_report` | отметка отправки недельного отчёта: `delivery` (`email` / `telegram`), `sent_at` | `(company_id, week_start, delivery)` |
| `me_day` | пересчитанный день: `canon_minor` (Σ канона без справочных), `unallocated_minor`, `cost_price_minor`, листингов без себестоимости, версия правил (`stale` — изменилась отметка самовыкупа) | `(company_id, channel, connection_ref, operation_date)` |
| `me_self_buyout` | отметка самовыкупа «N штук SKU в дату»: `quantity` (> 0), `agent_fee_minor` (вознаграждение агента за N штук, ≥ 0), `goods_returned`, `sale_price_minor` (цена продавца за штуку, > 0; NULL — не указана), `purpose` (`SelfBuyoutPurpose`: `promotion` — по умолчанию, `goods_return` — выкуп ради возврата своего товара), `updated_at`, `updated_by`; сущность-схема `SelfBuyout`, запись — `SelfBuyoutStore` (DBAL) | `id`; unique `(company_id, listing_id, buyout_date, sale_price_minor, purpose)` `NULLS NOT DISTINCT`, индекс `(company_id, buyout_date)` |

- Расчёт дня — `DayEconomicsCalculator` (чистая функция): себестоимость — цена на дату (D5) × штуки двумя строками уровня
  `cost_price`: продано (`cost_price`, минус) и возвращено (`cost_price_return`, плюс), их сумма — `me_day.cost_price_minor`; реклама без SKU из канона — каждый вид по долям SKU в статистике легаси своего вида (клики —
  `legacy_clicks_share`, оплата за заказ — `legacy_order_share`; нет статистики — без SKU); хранение без
  SKU — по остатку на дату (`stock_share`), без остатков — по выручке, уровень СМ3; логистика до покупателя
  без SKU (`logistics_to*`) — по отгруженным штукам (`sales_qty_share`), нет штук — по выручке; прочие прямые
  (СМ1) без SKU — по выручке SKU за день (`revenue_share`, D3); прямые — на СМ1 с `measure` своего вида (у SKU —
  та же статья и уровень, что в итоге кабинета); общие без SKU — по выручке на «общие». Разнесение — пара строк (доля на SKU и обратная без SKU), поэтому
  Σ строк без `cost_price`/`info` = `canon_minor`, строки без SKU — нераспределённое.
- `MarketplaceEconomicsFacadeInterface::directSelfBuyouts(companyId, from, to, channel, vatRates)` — прямые переносы по листингам и датам в копейках, включая НДС и разделение оплаты агента и потери товара; `goodsReturnQuantity` и `goodsReturnExpense` — часть с целью «Возврат товара». Только пересчитанные дни, без доли пулов.
- Цель самовыкупа (`SelfBuyoutPurpose`) меняет только ключ строк витрины: продвижение — `self_buyout` и `self_buyout_pool`,
  возврат товара — `self_buyout_return` и `self_buyout_return_pool`; `measure` и суммы те же. Отметки двух целей с одной ценой
  (или без цены) делят продажи дня подряд, продвижение первым. Ниже ключи названы для продвижения.
- Самовыкупы (`DayEconomicsCalculator::selfBuyouts`, ключ `self_buyout`, `SelfBuyoutMark`): номер заказа неизвестен,
  отметка — штуки SKU за день, с ценой продавца за штуку или без неё. С ценой (`Domain\SalePrices`): n = min(отмечено,
  продано по этой цене); операции с той же ссылкой `source_refs`, что у этих продаж (СПП, комиссия, логистика
  отправления), — долей n среди продаж по цене, операции без ссылки (эквайринг Ozon) — по штукам, со ссылкой возврата
  или продажи без количества — не переносятся; продажи по цене нет — ничего не переносится. Один SKU дважды в одном отправлении по разным ценам: ссылка
  общая, комиссия и СПП делятся по штукам. За день у SKU — отметки без цены либо отметки с ценами, по одной на цену и цель; доли «по
  штукам» идут подряд (`partAfter`) и вместе не превышают дня. Потеря невернувшегося товара при нескольких отметках —
  отдельная строка `external` без штук. Без цены: n = min(отмечено, продано `sale` SKU за день); доля n / продано строк SKU видов
  `sale`, `spp`, `coinvestment`, `commission*`, `logistics_to*`, `acquiring` — минусом в своей статье, плюсом (кроме
  справочных) одной строкой `self_buyout` уровня `md2`. Доли пулов, разнесённые на SKU (ключи `legacy_clicks_share`,
  `legacy_order_share`, `revenue_share`, `sales_qty_share`, `stock_share`), делятся пропорционально штукам: n / продано —
  обратной строкой той же статьи и уровня (реклама — в своём виде `ads_cpc` / `ads_pay_per_order`) и плюсом в `self_buyout`
  `md2`, ключ `self_buyout_pool`; СМ3 SKU от этого не меняется, СМ2 уменьшается на долю пулов СМ3. Вне канона —
  уровень `external`, строка `self_buyout` с n штук: оплата за товар = −(доля продажи − доля СПП и соинвестирования),
  вознаграждение × n / отмечено, себестоимость не вернувшегося товара. Себестоимость n штук сторнируется строкой
  `cost_price` с ключом; `me_day.cost_price_minor` и `costPrice()` её не видят — ОПиУ считает самовыкуп продажей.
  Отметка без продаж в этот день (n = 0) ничего не переносит. Уровни `cost_price`, `info`, `external` — вне тождества
  с каноном (`EconomicsLevel::OUT_OF_CANON_SQL`); затраты гейта и `daySums()` — без строк с ключами
  `DayEconomicsCalculator::SELF_BUYOUT_KEYS_SQL` (все четыре ключа).
- `SkuMetrics::$selfBuyout` и `$selfBuyoutQty` — обе цели; `$goodsReturn` — часть с целью «Возврат товара». В `ads`, ДРР и
  CAC входит `selfBuyout − goodsReturn`; СМ2 = СМ1 + `ads` + `goodsReturn`, поэтому СМ2 и СМ3 от цели не зависят.
- В управленческих отчётах `SkuMetrics` исключает штуки, полную выручку, справочные скидки и восстанавливает себестоимость.
  Технические переносы расходов МП и пулов из витрины игнорируются при чтении. Полный НДС реализации остаётся в НДС.
  Оплата товара в `external` взаимно погашается с выручкой выкупа за вычетом скидок. Расход обеих целей состоит из
  вознаграждения и стоимости невозвращённого товара. Правило применяется к историческим дням без пересчёта витрины.
- Запись отметок — `SaveSelfBuyoutsAction(companyId, list<SelfBuyoutInput>, ?userId)`: пакет ≤ 5000 целиком или ничего,
  значение заменяет прежнее для листинга, дня, цены и цели (повтор ничего не меняет); строка с ценой уточняет отметку той же
  цели без цены, без цены рядом с ценами — ошибка; строка без цели сохраняет цель заменяемой отметки, новая —
  продвижение; `id` — правка этой отметки, в том числе её цены и цели; листинг — компании
  (`MarketplaceFacade::getListingsMetaByIds`), дата не в будущем, без дублей в пакете (`InvalidSelfBuyoutException`).
  `DeleteSelfBuyoutAction(companyId, id)` (`SelfBuyoutNotFoundException`). Транзакцией владеет Action: отметки и
  `EconomicsStore::invalidateDays` (`rules_version = 'stale'`) — одна транзакция; cron пересчитывает такие дни через
  `staleDays` первыми, раньше дней прежней версии правил. Порядок блокировок модуля: день канона (`mo:…`, только
  пересчёт) → дата отметок компании `me-sb:{company}:{date}` (`lockSelfBuyoutDates`, несколько — по возрастанию;
  есть и у дня, которого в витрине ещё нет) → день витрины `me:…` (по возрастанию ключа) → строки `me_self_buyout`.
  Правка отметок блокирует производный день витрины раньше строки-источника — осознанно: пересчёт строки отметок не
  блокирует, а дата отметок держит и первый пересчёт дня, поэтому правка во время пересчёта не теряется.
- Право «Самовыкупы» (`Module::SELF_BUYOUTS`, `ModuleAccess::SELF_BUYOUTS_READ|WRITE`): контроллеры `SelfBuyout*` — в
  `ModuleAccessMap::EXACT` под этим модулем (read-гейт) и дополнительно `MARKETPLACE_READ` (подраздел «Маркетплейсов»),
  запись, удаление и импорт — `SELF_BUYOUTS_WRITE`; журнал подписывает авторов `CompanyFacade::userEmails`. Системные
  шаблоны — уровнем «Маркетплейсов»: «Владелец», «Полный доступ» и «Менеджер маркетплейсов» — запись, «Менеджер по продажам» —
  чтение, «Финансист» — «нет» (миграции `Version20261221170000`, `Version20261221190000`); своим шаблонам владелец выдаёт
  право сам. Без права чтения R1, R2 и xlsx — только вид «как в отчёте МП» (`SkuEconomicsRequest::filter(…, $selfBuyoutsAllowed)`,
  `selfBuyoutsAllowed` в props R1 и view «Динамики»): ни вкладки «Самовыкупы» (во всех вкладках раздела — `is_granted`),
  ни переключателя, ни колонок. Недельный отчёт R3 идёт как прежде (управленческий вид).
- Журнал изменений отметок — общий `audit_log` (`SelfBuyoutAudit`, `entity_class` = `SelfBuyout`): `SaveSelfBuyoutsAction`
  читает прежние значения под `FOR UPDATE` (`SelfBuyoutStore::lockExisting`) и пишет CREATE / UPDATE только для
  изменившихся (повтор пакета журнал не пишет), `DeleteSelfBuyoutAction(companyId, id, ?userId)` — DELETE с прежним
  значением; в транзакции записи. `diff` — поле → [было, стало]: `listing_id`, `buyout_date` всегда, `quantity`,
  `agent_fee_minor`, `goods_returned`, `sale_price_minor` — изменившиеся; у добавления и удаления без цены её нет.
- API отметок самовыкупа (`Controller\Api\SelfBuyout*`, право «Самовыкупы»): `GET /api/marketplace-economics/self-buyouts?from&to&page&limit` — отметки
  периода (≤ 366 дней, Pagerfanta ≤ 200, `SelfBuyoutStore::listQuery`) с товаром, `matched_quantity` (штук,
  учтённых витриной дня: строки `self_buyout` уровня `external`; у отметки с ценой — продано по ней в каноне), `sale_price`,
  `sold_quantity`, `averaged` (цены нет, а продажи дня — по разным) и `pending` (версия правил дня витрины не
  текущая); `revenue` (выручка, убранная из продаж), `cost_price_unit`, `cost_price_return` (возврат себестоимости) — доля
  отметки в суммах витрины за день, NULL — не учтено или пересчитывается, `cost_price_missing` — штуки учтены, а себестоимость
  не задана; `totals` — весь период, а не страница, `totals.pending` — дни периода пересчитываются (`SelfBuyoutStore::totals`, те же строки витрины, что у R1 и R2, поэтому
  возврат себестоимости сходится с ними до копейки); `GET …/self-buyouts/sales?listing_id&date` — продажи товара за день: цена продавца, оплата покупателя, штук
  (`SelfBuyoutSales`); `GET …/self-buyouts/hints?from&to` — подсказки «похоже на самовыкуп» (`SelfBuyoutHints`): неотмеченные
  продажи дешевле 20 % обычной цены товара (медиана за период и 60 дней до него, продаж не меньше 3), свежие 200 и `total`;
  расчёт не меняют; медиана — по всем продажам, поэтому у товара, проданного в основном самовыкупами, подсказок нет; отметка без цены закрывает весь день, с ценой — свою цену; `POST …/self-buyouts` `{items: [{listing_id, date, quantity, agent_fee?, goods_returned?, sale_price?, id?, purpose?}]}` →
  `SaveSelfBuyoutsAction`; `DELETE …/self-buyouts/{id}` → `DeleteSelfBuyoutAction`; `GET …/self-buyouts/listings?q=`
  — активные товары компании (SKU, артикул продавца, название; ≤ 20; поиск — в памяти по всем активным листингам); `POST …/self-buyouts/import` (xlsx ≤ 10 МБ,
  поле `file`) — предпросмотр без записи: `SelfBuyoutXlsxReader` (колонки по заголовку: «Дата», «Артикул», «Штук»,
  необязательные «Цена продажи, ₽», «Маркетплейс», «Вознаграждение, ₽», «Цель») → `SelfBuyoutImportParser` (артикул — SKU
  маркетплейса или артикул продавца, неоднозначный — ошибка строки; дата ДД.ММ.ГГГГ, ГГГГ-ММ-ДД или ячейка-дата),
  исправные строки остров отправляет в `POST …/self-buyouts`. `GET …/self-buyouts/template` — шаблон xlsx
  (`SelfBuyoutTemplateXlsx`): лист «Самовыкупы» — заголовки ридера без строк, «Товары» — активные товары компании,
  «Как заполнить». `GET …/self-buyouts/history?page&limit` — журнал изменений (`SelfBuyoutHistoryResponse`: когда, кто —
  e-mail участника через `CompanyFacade::listMembers`, действие, товар, дата, было/стало штук, вознаграждения, «вернулся», цели). Товары — через `SelfBuyoutListings`
  (`MarketplaceFacade`, свой DTO `SelfBuyoutListing`). CSRF изменяющих запросов — заголовок `X-CSRF-Token`, id
  `marketplace_self_buyouts` (`SelfBuyoutApiCsrfListener` по имени маршрута `api_marketplace_economics_self_buyouts*`;
  токен — `csrfToken` в props вкладки «Самовыкупы»). В списке `day_counted` — день есть в витрине (иначе «ещё не
  посчитан», а не «нет продаж»). Ошибки: 422 `invalid_self_buyout` / `validation_failed`,
  404 `self_buyout_not_found`, 403 `invalid_csrf`.
- Вкладка «Самовыкупы» — `GET /marketplace/economics/self-buyouts` (`SelfBuyoutsController`, shell острова
  `marketplace-economics-self-buyouts`, `features/self-buyouts`): отметки периода со статусом «учтено n из N»,
  добавить / изменить (штуки, цена, вознаграждение; товар и дата — ключ) / удалить, загрузка xlsx с
  предпросмотром. Props: `canWrite` (`MARKETPLACE_WRITE`, без него — только просмотр), `csrfToken`, `today`.
  Вкладки раздела — `marketplace_economics/_tabs.html.twig` (у островов — тот же список в `*View.tsx`): «По SKU (NEW)» — R1,
  «По SKU» — легаси `/marketplace-analytics/unit-extended`, на его странице та же строка. Вкладка «Самовыкупы» есть у всех страниц раздела; «Динамика» — переключатель «Как в отчёте МП» (`self_buyouts=0`).
- Возврат товара самовыкупа подразумевается: признака нет в форме, списке и шаблоне xlsx (колонка в файле не читается);
  `goods_returned` в API необязателен (по умолчанию true), в БД и расчёте остаётся: прежняя отметка с «не вернулся» считается
  с потерей товара, пока её не изменят, — правка из формы делает её обычной (в журнале — «Товар вернулся: нет → да»).
- Себестоимость R1/R2/xlsx разложена: `cost_price` = `cost_price_sold` (все продажи, «−») + `cost_price_returns` (возвраты
  покупателей, «+») + `cost_price_self_buyout` (самовыкупы, «+»; в виде «как в отчёте МП» — 0, колонки нет). В Unit Extended —
  `costPriceTotal` = `costPriceSold` − `costPriceReturns` − `buyoutCostPrice`; себестоимость там — из `marketplace_sales.cost_price`
  (записана в продажу), а не цена на дату, как в витрине: если цену задали или изменили после загрузки продажи и продажи не
  пересчитаны, либо день витрины ждёт пересчёта, возврат отличается от R1 и списка самовыкупов.
- Вид отчётов R1/R2/xlsx: `self_buyouts=1` (по умолчанию, «Управленческий») — самовыкупы вынесены из продаж: рекламные —
  в продвижение, ради возврата товара — в `goods_return`; `self_buyouts=0` («Как в отчёте МП», `SkuEconomicsFilter::$selfBuyouts = false`) — запрос без строк
  с ключами `SELF_BUYOUT_KEYS_SQL`, самовыкупы — обычные продажи. Показатели `self_buyout_qty`, `self_buyout`,
  `self_buyout_per_unit` (`SkuMetrics::selfBuyoutPerUnit()`, расход «+»), `self_buyout_share` (% от органики +
  самовыкупов, `selfBuyoutShare()`), `goods_return` — в ответе, сортировке и xlsx (в виде «как в отчёте МП» колонок нет). R2
  «Динамика» и её xlsx — колонка «Продвижение» (всё продвижение), «Самовыкупы» и «Возврат товара выкупом» в управленческом виде.
- R1/R2 «Не разносить» (`alloc=0`, `SkuEconomicsFilter::$allocated = false`) — запрос без строк с
  `allocation_key` (пары разнесения дают 0), кроме `self_buyout` и `self_buyout_return` (перенос доли пулов уходит вместе с пулами): у SKU только свои затраты, затраты без SKU — в
  «Нераспределено», итог кабинета тот же.
- `app:marketplace-economics:refresh` (cron `*/15` со сдвигом 5 мин после перевода; `--recent=45` ночью;
  `--from/--to` вручную; дни с прежней `RULES_VERSION` пересчитываются сами) — точка входа и владелец транзакций: день — одна транзакция,
  `RefreshEconomicsDayAction` → `takeDay` (блокировка дня канона, снятие отметки) → замена дня витрины
  под `pg_advisory_xact_lock` `me:…`. Порядок блокировок — день канона раньше дня витрины.
- Гейт `app:marketplace-economics:health-check` (cron 09:30 МСК): Σ витрины дня ≠ Σ канона или заменённый
  день не пересчитан дольше 60 мин — `error`, exit 1.
- Отчёт R1 «Экономика SKU» — `GET /marketplace/economics` (`SkuEconomicsController`, доступ
  `MARKETPLACE_READ`): shell React-острова `marketplace-economics-sku` в общем `base.html.twig`
  (`assets/react/modules/marketplace-economics/features/sku-economics/`). Контроллер отчёт не строит и фильтры
  адреса не разбирает: отдаёт острову props — период по умолчанию (`SkuEconomicsRequest::defaultPeriod()`),
  категории и теги компании, названия каналов, адреса API и соседних экранов; данные остров берёт из API R1
  (ниже), состояние держит в адресе под теми же именами параметров, умолчания в адрес не пишет.
  `?format=xlsx` на адресе страницы — редирект на API экспорта с теми же параметрами. Отбор: период ≤ 366 дней
  (иначе 422), канал (`?channel=ozon|wildberries`, фильтр виден при двух каналах, метка канала у SKU и колонка
  «Канал» в xlsx), кабинет, теги, поиск, сортировка кликом по шапке, «с разнесением / без», Pagerfanta ≤ 200.
  `SkuEconomicsReportBuilder` — свод `me_day_line` за период и прошлый период той же длины
  (`SkuEconomicsQuery`), уровни — `SkuMetrics`. Без фильтра итог = кабинет (SKU + нераспределённое);
  с тегами, категорией или поиском — Σ строк. Нет витрины — пустое состояние со ссылкой на легаси-экран.
- R1 на экране и в xlsx добавляет к строкам витрины листинги с положительным остатком без движения
  (`SkuEconomicsReportBuilder::build`, `includeStock`). Остаток — доступные штуки Inventory по каналу
  на конец периода, стоимость — количество × цена листинга на эту дату. Отсутствие снимка или цены —
  `null` в соответствующей колонке, известный ноль сохраняется. Суммы по известным значениям, даты,
  устаревшие снимки и пропуски цен в `stock_notes`. При фильтре кабинета остатки канала доступны,
  только если в витрине компании у канала один кабинет. Недельная рассылка и динамика не добирают
  товары без движения.
- Доли R1 и XLSX после сумм возврата себестоимости, комиссии, логистики туда и обратно, эквайринга, прочих СМ1, рекламы, подписок и прочего продвижения — поля с суффиксом `_pct` (сортировка `Pct`). Возврат берётся со знаком прихода, затраты с обратным знаком, компенсации уменьшают долю. Делитель — выручка до СПП, два знака, при выручке ≤ 0 — прочерк. Для групп и итога расчёт по суммам.
- R1 и его XLSX — «Себес. %» (`cost_price_sold_pct`, сортировка `costPriceSoldPct`) = −100 × `cost_price` / `revenue` до СПП, два знака. Для групп и итога берутся суммы, при выручке ≤ 0 — null (прочерк).
  Числитель — итоговая себестоимость с учётом возвратов покупателей и восстановления себестоимости самовыкупов. В режиме «Как в отчёте МП» восстановление по самовыкупам исключено и из расчёта доли.
- R1 показывает артикул, возвраты в штуках и рублях (сумма со знаком уже включена в выручку),
  комиссию и СМ на нетто-единицу (при нуле штук — пусто), ROI от СМ3 к себестоимости при положительной
  себестоимости. СМ3/ед. и ROI на экране и в файле только с разнесением. Затраты МП = СМ3 − валовая прибыль
  в обоих режимах, с компенсациями, без НДС и себестоимости. Расшифровка `cost_details` по видам витрины,
  включая суммарную долю общих расходов. В `ads` остаётся всё продвижение СМ2, включая рекламу
  (клики и заказы), подписки (включая Premium) и прочее. ДРР и CAC от всего продвижения.
- Карточки R1 получают `previous_total` и изменения в рублях `kpi_change` за соседний период той же длины.
  Тот же отбор применяется независимо к обоим периодам до пагинации. Без операций по отбору
  в прошлом периоде изменение равно `null`.
- Категории и теги листингов в R1 (модуль Marketplace, при чтении через
  `ListingCategoryFacadeInterface::categoriesForListings()` и `ListingTagFacade::tagsForListings()` — по одному
  запросу на отчёт; витрина и запрос не меняются): колонки «Категория» и «Теги» (группа «Листинг», на экране и в
  xlsx после «Канал»), фильтр `?category[]=<uuid>|none` (несколько; скаляр `?category=` принимается), теги
  `?tags[]=` с `?tags_mode=all` — все выбранные, иначе любой. Группировка `?group=category|tag`
  (`SkuEconomicsReport::$groupBy`): группа (`SkuEconomicsGroup`, `id` категории или тега) — `SkuMetrics::merge()`
  строк, проценты из сумм; группы по выбранной сортировке, «Без категории» / «Без тегов» последней; без пагинации.
  По категориям: название — ссылка на R1 с фильтром категории; Σ групп + «Нераспределено» = итог кабинета (без
  фильтров); в пояснении — доля выручки строк с категорией; xlsx — первая колонка «Категория», строки по группам,
  без групповых подытогов. По тегам: листинг входит целиком в каждую свою группу, поэтому Σ групп может быть больше
  итога, «Итого» — каждый листинг один раз (пояснение на экране); тег — ссылка на R1 с `tags[]=<id>`, «Без тегов» без
  ссылки; xlsx — плоский список листингов с колонкой «Теги».
- Каскад `SkuMetrics` (как ОПиУ шаблона маркетплейса): выручка (до СПП) → выручка с СПП = выручка − СПП −
  соинвестирование (`ads_settlement` в СПП не входит) → НДС к уплате = выручка с СПП × ставка / (100 + ставка)
  → выручка без НДС → СМ1 / СМ2 / СМ3 от выручки без НДС; проценты и ДРР — от выручки до СПП. Ставка —
  `VatRatesByMonth`: `CompanyTaxProfileFacadeInterface::taxProfileOn()` на первый день каждого месяца периода,
  `VatMode::ratePercentOn()`; `SkuEconomicsQuery` считает НДС в SQL (`numeric`, без float) с округлением по
  листингу × дню и сворачивает в ключ (листинг / шаг) — итоги R1 и R2 совпадают при любом шаге. Нет профиля или
  «без НДС» — 0. Уровни с НДС общие для R1, R2, xlsx (с ДРР) и R3 (в письме — «СМ — за вычетом НДС»).
- Классы ABC строк SKU считаются по выручке до СПП с учётом возвратов и по СМ3 за период, после отбора кабинета, канала, тегов и категории, до поиска и пагинации. Без разнесения доступен только класс оборота.
- Колонки R1: обязательные — SKU, наименование, продано, выручка, СМ1, СМ2, СМ3 (с разнесением) и % итогового
  уровня; остальные скрываются окном «Колонки» (в острове — `ColumnPicker`, набор колонок — `columns.ts`, id
  колонки = id сортировки API), скрытые хранятся в `localStorage` браузера
  (`marketplace-economics:hidden-columns`) и применяются только к необязательным колонкам текущего
  вида (с разнесением / без), новые колонки видны по умолчанию; xlsx — все колонки.
- API отчёта R1 — `GET /api/marketplace-economics/sku` (`Controller\Api\SkuEconomicsReportController`) и
  `GET /api/marketplace-economics/sku/export` (`SkuEconomicsExportController`, xlsx). Вход у обоих один —
  `Api\Request\SkuEconomicsRequest` (`MapQueryString`; имена как в адресе страницы: `from`, `to`, `q`, `channel`,
  `connection`, `category[]`, `tags[]`, `tags_mode`, `group`, `alloc`, `self_buyouts`, `sort`, `dir`, `page`, `limit`; период по
  умолчанию — 30 дней по вчера), поэтому таблица и файл читают один набор. Выход —
  `Api\Response\SkuEconomicsResponse` (snake_case): строки страницы (Pagerfanta ≤ 200) либо группы целиком,
  «Нераспределено», «Итого», кабинеты (`connections` — id, `connection_labels` — их подписи
  `MarketplaceFacade::getConnectionLabels()`; в интерфейсе id не показывается, в адресе фильтра остаётся), каналы,
  дни витрины. Показатели — готовые значения `SkuMetrics`
  (`SkuEconomicsMetricsResponse`): суммы — рубли десятичной строкой со знаком канона, проценты — число или
  null; формул на фронте нет. Ошибки ввода — 422 `{error: {code, message, fields?}}`
  (`MarketplaceEconomicsExceptionListener`: `validation_failed`, `invalid_report_filter`, `page_out_of_range`).
  Остров шлёт `company` — компанию своей страницы: если активную сменили в другой вкладке, оба адреса отвечают
  409 `company_changed` (`ActiveCompanyChangedException`) вместо отчёта другой компании под прежней шапкой,
  остров перезагружает страницу. Без `company` сверки нет.
- Сортировка R1 — `SkuEconomicsFilter::SORTS`: id любой колонки отчёта (`sort`, `dir`). Затраты (в каноне со
  знаком «−») идут по величине расхода, текст — без учёта регистра естественным порядком (`strnatcmp`: числа
  внутри текста — по величине, порядок транзитивен), ABC — класс A первым «по убыванию», пустое
  значение — в конце при любом направлении, равные — по id листинга. Группы — по той же колонке, по колонке
  листинга — по названию; группа без категории / тегов последней. xlsx — в том же порядке.
- Отчёт R2 «Динамика» — `GET /marketplace/economics/dynamics` (`EconomicsDynamicsController`, вкладка рядом с
  R1, те же фильтры + шаг день / неделя / месяц, `?format=xlsx`): `EconomicsDynamicsReportBuilder` —
  `SkuEconomicsQuery::byStep` (`date_trunc`, неделя с понедельника), все шаги периода (пустые — нули, края
  обрезаны периодом), график — встроенный SVG. Таблица — свежие периоды сверху, график и xlsx — по возрастанию дат. Набор SKU при тегах или поиске берётся из R1 за тот же
  период, поэтому итог R2 = итог R1.
- Гейт витрины дополнительно: за 7 дней Σ |нераспределённого| > 1 % затрат компании — `error`.
- `MarketplaceEconomicsFacadeInterface::costPrice(companyId, from, to, ?channel): EconomicsCostPrice` — себестоимость за период: `amountMinor` нетто (Σ `me_day.cost_price_minor`, обычно ≤ 0), `returnsMinor` — Σ строк `cost_price_return` (≥ 0, входит в нетто), `daysWithout` — дней с проданным или возвращённым без цены; потребитель — проекция ОПиУ.
- `MarketplaceEconomicsFacadeInterface::daySums(companyId, from, to): list<EconomicsDaySum>` — Σ строк
  витрины дня (без себестоимости и справочных), нераспределённое и затраты для экрана R10. Только чтение.
- Отчёт R3 «Неделя» — `app:marketplace-economics:weekly-report` (cron `0 9 * * 1` МСК; `--week`, `--company`,
  `--dry-run`): за прошлую неделю R1 (`SkuEconomicsReportBuilder`, с разнесением) → сводка
  `WeeklyEconomicsSummary` (итог против прошлой недели, топ-5 роста и падения СМ2 — SKU с меткой канала, SKU в
  минусе, ДРР > 20 %, самовыкупы недели и SKU с долей самовыкупов > 20 % (`HIGH_SELF_BUYOUT_SHARE`), при двух
  каналах — выручка и СМ2 каждого = R1 с фильтром канала)
  и xlsx R1 владельцу компании на почту (`NotificationRouter`, синхронно) и привязанным пользователям в
  Telegram (`TelegramFacadeInterface::sendDocumentToCompany`). Включение — `ECONOMICS_WEEKLY_REPORT_COMPANIES`
  (UUID через запятую, `*` — все, пусто — выключено). Журнал `me_weekly_report` (ключ
  `(company_id, week_start, delivery)`): отметка `INSERT … ON CONFLICT DO NOTHING` до отправки, сбой или
  0 получателей — отметка снимается; повтор прогона дошлёт только неотправленное. Транзакций нет.

## Модуль MarketplaceFunnel

### MarketplaceFunnel: таблица воронки продаж

Модуль задачи `docs/tasks/marketplace-funnel` (этап 5).

**Устав.** Причина изменений — ступени воронки маркетплейсов (показы, переходы в карточку, корзины,
заказы, выкупы). Модуль переводит факты `ozon.analytics.funnel`, `wb.analytics.funnel` и `wb.analytics.search` из `MarketplaceRawFacts`
в дневную таблицу. В модуле не должно быть: денег канона, статей ОПиУ, экономики SKU, листингов,
обращений к API маркетплейсов. Зависимости — фасады `MarketplaceRawFacts` и `Marketplace` (названия листингов) (гейт
`ModuleBoundaryRules::test_marketplace_funnel_stays_out_of_money_and_legacy`).

| Таблица | Что | Ключ |
|---|---|---|
| `mfn_day` | переведённый день источника кабинета: `channel`, `source`, ревизия фактов, версия правил, `available` (false — маркетплейс не отдал день по тарифу: «нет данных»), `row_count`, `control_sum` (Σ всех ступеней строк дня) | `(company_id, channel, connection_ref, operation_date, source)` |
| `mfn_row` | воронка товара за день: `marketplace_sku` (SKU Ozon, nmId WB), `source` (`total` — вся воронка, `search` — переходы из поиска WB; `search` — часть `total`, не слагаемое), `impressions`, `impressions_search`, `card_views`, `cart_adds`, `orders`, `revenue_minor`, `buyouts`, `cancels`, `returns`; ступень без данных — NULL | `(company_id, channel, connection_ref, operation_date, marketplace_sku, source)` |

- Ozon — `OzonFunnelTranslator`: метрики по порядку запроса сервиса (`ozon.FunnelMetrics`, 14 штук);
  другое число метрик — день не переводится. Запись `ozon:analytics.funnel:unavailable` — день без строк,
  `available = false`.
- WB — `WbFunnelTranslator`: `statistic.selected`; ступень без поля — NULL; общих показов и возвратов нет (NULL), первая ступень —
  `card_views` (`openCount`).
- Поиск WB — `WbSearchTranslator`: источник `search`, ступени `card_views` (`openCard`), `cart_adds`
  (`addToCart`), `orders`; остальные — NULL. Запись `wb:analytics.search:unavailable` (нет подписки «Джем») —
  день без строк, `available = false`. Видимость и средняя позиция остаются в фактах.
- `app:marketplace-funnel:translate` (cron `9-59/15`) — точка входа и владелец транзакций: день источника — одна
  транзакция, замена целиком под `pg_advisory_xact_lock` дня (`FunnelStore::replaceDay`). Переводится день
  с новой ревизией фактов или другой версией правил (`FunnelRow::RULES_VERSION`). Все кабинеты с фактами.
- Гейт `app:marketplace-funnel:health-check` (cron 09:43 МСК): день с фактами не переведён; строки
  `mfn_row` дня расходятся с `mfn_day` (число строк, контрольная сумма).
- Товар хранится идентификатором маркетплейса: строка без листинга не отбрасывается, листинг находит читатель.
- JSON API экрана (доступ `module.marketplace.read`): `GET /api/marketplace-funnel` — страница товаров, итог по всему
  отбору, каналы и источники компании; `GET /api/marketplace-funnel/export` — тот же отбор файлом xlsx. Параметры —
  `FunnelRequest` (`from`, `to`, `channel`, `source`, `q`, `sort`, `dir`, `page`, `limit` ≤ 200, `company`). Ошибки
  `{error: {code, message, fields?}}` — `MarketplaceFunnelExceptionListener`: 422 `validation_failed`,
  `invalid_report_filter`, `page_out_of_range`; 409 `company_changed`.
- Экран R9 `/marketplace/funnel` (`FunnelController`, доступ `module.marketplace.read`) — shell React-острова
  `marketplace-funnel` (`assets/react/modules/marketplace-funnel/features/funnel`), состояние — в адресе; прежняя ссылка
  `?format=xlsx` ведёт на API экспорта. Отчёт:
  `FunnelReportQuery` (всегда с `companyId`) суммирует ступени по товарам за период, `FunnelReportBuilder`
  подставляет названия листингов (`Marketplace\Facade`), считает итог и сортирует. Ступень без данных —
  «нет данных», не ноль; дни `available = false` показаны числом в пояснении.
  Фильтр `source` (`FunnelReport::SOURCES`) выбирает источник строк и дней; виден компании, у которой
  есть дни поиска. Источники не складываются: без фильтра — только `total`.

## Модуль MarketplaceOperations

### MarketplaceOperations: канон операций маркетплейсов

Второй модуль нового контура (`docs/tasks/marketplace-profit-pipeline/DATA.md` §5, §9).

**Устав.** Причина изменений — общая модель операций всех каналов. Модуль хранит операции, которые
пишут переводчики каналов, и проверяет их вход. В модуле не должно быть: правил Ozon / WB, разбора
исходных записей, статей ОПиУ и проектов, себестоимости, агрегатов и отчётов. От канала остаётся
строка `channel` (гейт `ModuleBoundaryRules::test_marketplace_operations_knows_no_channels`); запись
только через фасад (модуль в `MODULES_WITH_FACADE`).

| Таблица | Что | Ключ |
|---|---|---|
| `mo_operation` | операция: `channel`, `connection_ref`, `operation_date`, `listing_id` (пусто — без SKU), `source_type` (код маркетплейса как есть), `kind`, `amount_minor` + `currency`, `quantity`, `source_refs` jsonb, `rules_version`, `allocation_key` | `id` UUID v7; индекс `(company_id, channel, connection_ref, operation_date)` |
| `mo_dirty_window` | день кабинета заменён после последнего пересчёта витрины | `(company_id, channel, connection_ref, operation_date)` |

- Вид — enum `OperationKind` с уровнем `CascadeLevel` (`revenue` / `md1` / `md2` / `overhead` /
  `info`). Сверка с кабинетом — по `source_type`, экономика — по `kind`. Сторно — тот же вид и
  `source_type` с обратным знаком.
- `MarketplaceOperationsFacadeInterface::replaceDay(DayOperations): int` — замена дня кабинета
  целиком: `pg_advisory_xact_lock` дня → `DELETE` дня → `INSERT` порциями по 500 → отметка
  `mo_dirty_window`. **Коммитит вызывающий** (Action / Handler переводчика); без активной транзакции —
  `\LogicException`. Блокировка одна на вызов; переводчик, который заменяет несколько дней в одной
  транзакции, берёт их по возрастанию даты.
- Чтение для витрины: `dirtyDays(limit, ?markedBefore)` и `days(from, to)` — списки `DayWindow`
  (`@companyScopeExempt`, cron); `takeDay(DayWindow): list<OperationRecord>` — та же блокировка дня, что у
  `replaceDay`, операции и снятие отметки `mo_dirty_window`. **Коммитит вызывающий** (команда витрины);
  без транзакции — `\LogicException`; откат вызывающего возвращает отметку.
- Самовыкупы: `saleOperations(companyId, datesByListing)` — операции `sale`, `return`, `spp`, `coinvestment` листингов в указанные дни, с `sourceRefs`; `cheapSales(companyId, from, to, historyDays, belowPercent, minSales)` — продажи дешевле доли медианы цены товара (`CheapSale`). Только чтение.
- Проекция ОПиУ: `plSums(companyId, from, to, ?channel): list<CanonPlSum>` — Σ по (канал, кабинет, день, вид, код источника), все виды; начисления и списания ключа — отдельными строками; `companyIds()` — компании с операциями (cron). Только чтение.
- Сверки: `daySums(channel, from, to, ?companyId): list<CanonDaySum>` — Σ канона по (компания, кабинет,
  день) без видов уровня «справочно»; без компании — гейт переводчика (`@companyScopeExempt`), с компанией —
  экран R10. Только чтение.

## Модуль MarketplaceOrders

### MarketplaceOrders: заказы и продажи по дню заказа

Модуль задачи `docs/tasks/marketplace-sales-plan` (Stage 4).

**Устав.** Причина изменений — факт продаж по дню заказа (когорты). Источник — только факты
`MarketplaceRawFacts`: `ozon.orders.fbo`, `ozon.orders.fbs` (отправления) и `wb.finance.sales-report.daily`
(строка «Продажа» с днём заказа `orderDt`). В модуле не должно быть: денег канона, легаси-заказов `Ingestion`,
привязки к листингам (делает потребитель), экрана (гейт `ModuleBoundaryRules::test_marketplace_orders_reads_raw_facts_only`).

| Таблица | Что | Ключ |
|---|---|---|
| `mord_line` | Ozon — строка SKU отправления (`status` `ordered` / `delivered` / `cancelled`, исходный `raw_status`), WB — продажа (`delivered`, `order_ref` = `srid`, `line_key` = ключ факта); `order_date` — день заказа по МСК, `period_date` — день фактов, `amount_minor` — до СПП за все штуки | PK `(company_id, channel, order_ref, line_key, connection_ref, source)`; замена — `(company_id, channel, connection_ref, source, period_date)` |
| `mord_day` | день фактов, переведённый в строки: ревизия, версия правил, число строк, Σ штук, Σ копеек | PK `(company_id, channel, connection_ref, source, period_date)`; `source` — `fbo` / `fbs` / `sales` |

- `app:marketplace-orders:translate` (cron `11-59/15`) — точка входа, коммитит сама: день — одна транзакция,
  `pg_advisory_xact_lock('mord:' || dayKey)` → день с более новой ревизией не перезаписывается → удаление
  строк дня → вставка → upsert `mord_day`. День
  переводится при новой ревизии фактов или смене `OrderLine::RULES_VERSION`; товар без SKU, количества,
  цены или с ценой не в рублях (Ozon `currency_code`, WB `currency`) — день не переводится. Отправление другого дня по МСК пропускается — оно
  переводится в своём дне.
- `app:marketplace-orders:health-check` (09:44) — непереведённые дни, расхождение контрольных сумм, строки
  без переведённого дня, статусы
  Ozon вне словаря (`docs/workflow/health-gates.md`).
- `MarketplaceOrdersFacadeInterface` — только чтение, не коммитит:
  - `cohortRows(companyId, from, to, ?channel): list<OrderCohortRow>` — «канал × день заказа × SKU × размер»:
    продано (шт, ₽ до СПП); у Ozon ещё заказано, отменено, в пути (= заказано − продано − отменено), у WB — `null`;
  - `coverage(companyId): list<OrdersCoverage>` — первый и последний день фактов канала, время перевода.
  - `gaps(companyId): list<OrdersGap>` — дни заказа с неполным фактом: день источника не переведён или не
    переводится; Ozon — сам день, WB — день отчёта и `WbSaleTranslator::SALE_LAG_DAYS` (30) дней до него.

## Модуль MarketplaceOzon

### MarketplaceOzon: переводчик Ozon

Третий модуль нового контура (`docs/tasks/marketplace-profit-pipeline/DATA.md` §4, §9; этап 4).

**Устав.** Причина изменений — Ozon (форма начислений, справочник типов). Модуль переводит
начисления by-day из `MarketplaceRawFacts` в канон и показывает расчёты с Ozon по балансу дня. В модуле не должно быть: правил WB, статей ОПиУ,
экономики и отчётов, обращений к API Ozon, зависимости от легаси (`Ingestion`, `MarketplaceAds`,
внутренности `Marketplace`). Зависимости — только фасады `MarketplaceRawFacts`, `MarketplaceOperations`,
`Marketplace` (листинги) (гейт `ModuleBoundaryRules::test_marketplace_ozon_uses_only_facades`).

| Таблица | Что | Ключ |
|---|---|---|
| `moz_source_type` | решение по коду Ozon: `kind` или `pending` (ждёт администратора), название, где встретился впервые, черновик ИИ | `source_type` |
| `moz_day` | переведённый день: ревизия фактов, ревизия статистики рекламы (`ads_revision`, 0 — не было), версия правил, `total_minor` (Σ `total_amount`) = `canon_minor` + `quarantine_minor`, операции без листинга | `(company_id, connection_ref, operation_date)` |
| `moz_quarantine` | компоненты с кодом без решения: сумма, число строк, до 20 ссылок на факты | `(company_id, connection_ref, operation_date, source_type)` |

- Коды: `ozon:field:{sale_amount|bonus|coinvestment|sale_commission}` (вид задаёт переводчик:
  `sale`/`return` по знаку, `spp`, `coinvestment`, `commission`), `ozon:service:{type_id}` (вид —
  `moz_source_type`, для кода без записи применяется `OzonAccrualTypeSeed`). Существующий `pending`
  ждёт подтверждения даже при добавлении вида в коде. `ozon:unexplained` — остаток, который разбор не
  объяснил (всегда карантин). `bonus` и `coinvestment` — справочно, в итог дня не входят.
- Формат продажи с 01.12.2026 (признак — `sale_commission` = null; `docs/tasks/ozon-byday-dec-format`):
  `ozon:field:seller_price` (`seller_price` × qty, `sale`/`return`), `ozon:calc:spp` (= выручка −
  `sale_amount`, `spp`), `ozon:field:coinvestment`, `ozon:field:commission`, `ozon:calc:spp_offset`
  (`sale_amount` − выручка) и `ozon:field:bonus:payout` (доплата Ozon сверх `sale_amount`) — оба
  `commission`, где Ozon держал зачёт СПП до 01.12. Легаси (`OzonAccrual*RawProcessor`, сверка
  `OzonRawAccrualTotalsQuery`) берёт ту же базу через `Marketplace\Ozon\Domain\OzonByDaySaleBasis`;
  зачёт СПП с `bonus` — строка `ozon_sale_commission` `…-spp-offset-product-N`.
- `app:marketplace-ozon:translate` (cron `*/15`, со сдвигом 5 мин после приёма фактов; `--relink` раз
  в сутки) — точка входа и владелец транзакций: день — одна транзакция, `TranslateOzonDayAction` →
  `replaceDay` (блокировка дня — внутри) + карантин + `moz_day`. День переводится, если ревизия
  фактов или рекламных отчётов того же дня выросла (`moz_day.ads_revision` — сумма ревизий обоих), сменилась `RULES_VERSION`, по коду его карантина
  принято решение или (`--relink`) есть операции без листинга.
- CPC кабинета (`ads_cpc` без SKU, by-day тип 41) разносится по листингам пропорционально расходу SKU
  из фактов `ozon.ads.statistics` того же дня (`AdsStatisticsShares`, наибольший остаток, Σ дня не
  меняется, `allocation_key = ads_statistics_share`). SKU без листинга и день без статистики — доля
  остаётся без SKU. Дата статистики = дата начисления CPC (сверка Вумджой, 14.11).
- Оплата за заказ (`ads_pay_per_order` без SKU, тип 54) — по расходу заказанных SKU из фактов
  `ozon.ads.statistics.orders` того же дня (`ads_orders_report`); отчёта нет или он без расхода — оценка по
  заказанному за день (`MarketplaceOrdersFacadeInterface::cohortRows`), нет заказов — по выручке SKU
  (`MarketplaceOperationsFacadeInterface::ESTIMATE_ALLOCATION_KEY` = `revenue_share`, сумма
  по кабинетам — `estimatedSums(companyId, from, to)`, колонка «По оценке» экрана R10); нет ни того, ни другого — без SKU.
  Отчёт загружен (даже пустой) — веса только из него, недостача больше 1 ₽ остаётся без SKU.
- Реклама из предоплаты: день с фактами `ozon.ads.expense` — пополнение (тип 33) справочно (`ads_settlement`),
  расход — `prepaymentSpent` кампании (`ozon:ads:prepayment:{вид}` по снимку `ozon.ads.campaigns`): SKU → `ads_cpc`,
  SEARCH_PROMO / ALL_SKU_PROMO → `ads_pay_per_order`, прочие — карантин; без отчёта расходов тип 33 — по решению. Сбой дня не останавливает остальные; один `error` на прогон.
- Гейт `app:marketplace-ozon:health-check` (cron 09:20 МСК): код без решения есть в карантине и впервые встретился больше 24 ч назад;
  день с фактами не переведён; за 45 дней Σ канона дня ≠ `moz_day.canon_minor` (сумма расхождения в
  рублях); последний день фактов кабинета старше D−2; отчёт по заказам дня ≠ оплате за заказ канона больше 1 ₽
  (дни до D−2 включительно: начисление приходит на D+2);
  оценка оплаты за заказ старше D−3 — `error`, exit 1.
- Экран «Выплаты Ozon» (`/marketplace/ozon/payouts?date=YYYY-MM-DD`, `OzonPayoutsController`, модуль доступа
  MARKETPLACE): дата по умолчанию — вчера (МСК), неверный формат — 422. `OzonPayoutsQuery::onDate` → `list<OzonCabinetOnDate>`:
  все кабинеты с загруженным балансом (`periods`), первый и последний загруженный день, расчёты по фактам
  `ozon.finance.balance` за 90 дней по выбранную дату (`OzonPayoutHistory`). Нет остатка на саму дату — расчётов нет,
  экран показывает «нет данных» и загруженный диапазон; соседний день не подставляется. Долг Ozon — `closing_balance`
  выбранного дня, выплата — день с `payments` ≠ 0 (дат выплат Ozon не отдаёт), следующая выплата — прогноз:
  последняя + нижняя медиана интервалов, «ожидалась» — только если данные дошли до этого дня. Соседние дни с остатком
  на начало ≠ концу предыдущего или выплата в чужой валюте — суммы кабинета скрыты, предупреждение. Минус — долг продавца.
  Только чтение, своих таблиц нет. В Баланс не пишет: книги не начаты (FOLLOW-UP `docs/tasks/ozon-finance-balance/plan.md`).
- `MarketplaceOzonFacadeInterface::dayStates(companyId, from, to): list<OzonDayState>` — переведённые дни
  (ревизия, актуальность правил, `total` / `canon` / `quarantine`) для экрана R10. Только чтение.
- `OzonAccrualTypeDictionary` читает справочник `ozon.finance.accrual-types` через `SourceFacts`, используя
  описание Ozon и его техническое имя как запасное название. Для известных кодов до поступления снимка
  доступно встроенное название. В конце прогона `RequestOzonSourceTypeDraftsAction` создаёт задачу
  `marketplace_source_type_draft` (ai-task v1.3) от `PLATFORM_COMPANY_ID` для кода с названием и без вида.
  Код с готовым видом в `OzonAccrualTypeSeed` ожидает подтверждения без запроса ИИ.
  При новом названии создаётся новая задача, повтор отправки использует ключ сохранённой задачи.
  `OzonSourceTypeDraftConsumer` применяет ответ только для текущего ожидающего `task_id`, пока код не подтверждён.
- Решение — администратор платформы на `/admin/marketplace/ozon-source-types` (`ROLE_ADMIN`, вне карты
  модулей компании): вид из `OperationKind`, название; `ConfirmOzonSourceTypeAction` — один `UPDATE` только
  для кода без решения. Форма показывает официальное название и отдаёт приоритет встроенному виду;
  черновик относится только к текущему названию. Если названия ещё нет, экран показывает ожидание
  описания Ozon. Дни карантина с подтверждённым кодом переводит следующий прогон.

## Модуль MarketplacePlProjection

### MarketplacePlProjection: ОПиУ маркетплейсов из канона

Шестой модуль нового контура (`docs/tasks/marketplace-pl-projection`).

**Устав.** Причина изменений — правила «операция канона → статья ОПиУ компании» и проекция ОПиУ по дням.
В документы ОПиУ, `pl_daily_totals` и закрытие месяца модуль **не пишет**: ОПиУ ведёт легаси. Зависимости —
`Finance\Facade` / `DTO` / `Enum` (статьи) и виды `MarketplaceOperations` (PHPat
`test_marketplace_pl_projection_reads_facades_only`); канон, переводчики и экономика SKU модуль не знают
(`test_pipeline_does_not_know_pl_projection`).

- `mpp_rule` (сущность-схема `ProjectionRule`, запись — `Infrastructure\Query\RuleStore`, DBAL): ключ — вид
  `kind` (для всех каналов или с `channel`) либо код источника `source_type` канала (вид пуст; форму держит
  CHECK `chk_mpp_rule_key`); `valid_from` — с какого дня действует (базовое — `Rule::BASE_DATE`);
  `pl_category_id = NULL` — «исключено из ОПиУ»; `origin` — `RuleOrigin` `preset` / `custom`;
  `template_version` — версия шаблона, записавшая `preset`. Unique
  `(company_id, kind, channel, source_type, valid_from) NULLS NOT DISTINCT`.
- Подбор — `Domain\RuleResolver::resolve(rules, kind, channel, sourceType, day): ?Rule`: среди действующих на
  день — код источника → вид × канал → вид, при равной точности — более поздний `valid_from`; `null` —
  правила нет («не сопоставлено»).
- Шаблон платформы — `Domain\MappingTemplate` (`VERSION`, `rules(): list<TemplateRule>`): код статьи
  стандартного дерева на каждый `OperationKind` (справочные виды — «исключено») и исключения по каналу и
  коду. Новый вид канона без строки шаблона роняет `MappingTemplateTest`. Правка шаблона — поднять `VERSION`.
  Правило шаблона действует с `TemplateRule::validFrom` (обычно `Rule::BASE_DATE`). Для Ozon `fine` → `OPEX_WH_PENALTIES` с 01.01.2027, для согласованных кабинетов c 01.11.2026 по отдельному датированному правилу. Синхронизация управляет только датой шаблона и сохраняет исторические версии.
  Шаблон повторяет базовый маппинг легаси (`default_cost_mapping.yaml`): услуга Ozon, которую легаси ведёт
  не в статью своего вида, — исключение по коду источника; паритет держит `TemplateLegacyParityTest`.
- `Application\Action\SyncTemplateAction(companyId, execute): TemplateSyncPlan` — приводит базовые `preset`
  к шаблону по кодам листов (`LEAF_INPUT`) дерева компании; ключ с `custom` не трогает; статьи нет — правила
  нет; `preset` вне шаблона удаляется. Транзакцией владеет Action, блокировка —
  `pg_advisory_xact_lock('mpp_rule:{companyId}')`. Консоль —
  `app:marketplace-pl-projection:sync-template --company-id=… | --all [--execute]` (без `--execute` — план;
  `--all` — компании с операциями канона); cron `40 * * * *` — `--all --execute`.
- Проекция — `Application\Service\ProjectionBuilder::build(companyId, from, to, ?channel): ProjectionReport`:
  `MarketplaceOperationsFacadeInterface::plSums()` (Σ канона по каналу, кабинету, дню, виду и коду источника)
  × правило на день. Считается при чтении, ничего не хранит. Строка `ProjectionLine` — канал × вид × код ×
  `ProjectionStatus` (`mapped` / `excluded` — правило без статьи / `unmapped` — правила нет) × статья;
  Σ канона = Σ трёх статусов. `ProjectionReport::amountsByCategory()` — рубли в знаке строки документа
  `marketplace_pl`, вход `FinanceFacade::calculatePlPreview()`.
- Расчётные строки (`ProjectionReport::$derivedByCategory`, в тождество канона не входят), статья — по коду
  листа в дереве компании: «Продажи с СПП» `REV_SPP_SALES` = продажи − СПП и соинвестирование продаж,
  «Возвраты с СПП» `REV_SPP_RETURNS` — то же по возвратам (`ProjectionBuilder::revenueWithSpp()`); себестоимость
  по `MarketplaceEconomicsFacadeInterface::costPrice()` (`ProjectionBuilder::costPrice()`): «Себестоимость продаж»
  `COGS_PRODUCT_REV` = нетто − `returnsMinor` (проданное), «Себестоимость возвратов» `COGS_PRODUCT_RET` =
  `returnsMinor`; листа `COGS_PRODUCT_RET` в дереве нет — нетто одной суммой в `COGS_PRODUCT_REV` и код в предупреждении. Нет статьи с кодом или у части проданного нет
  цены — предупреждение на экране.
- Экран — `GET /marketplace/economics/pl` (`marketplace_pl_projection`, `PlProjectionController`, вкладка «ОПиУ»,
  модуль `MARKETPLACE`): `from`, `to` (по умолчанию текущий месяц, МСК; не длиннее 366 дней), `channel`.
  Колонки дерева — новый расчёт, текущий (`Marketplace\Facade\LegacyPlPreviewFacadeInterface::amountsByCategory()` —
  «Итого» предпросмотра ОПиУ легаси) и разница; ниже — «не сопоставлено» и «исключено» по видам и кодам.
  Таблица повторяет дерево статей компании до границы — строки с кодом `CM3` и следующей `CM3K`
  (`Application\Service\TreeCut`), пустые строки на месте (`hide_empty=1` — скрыть); статьи ниже границы с
  суммой — блок «Ниже СМ3»; кода `CM3` в дереве нет — дерево целиком.

## Модуль MarketplaceQuality

### MarketplaceQuality: экран R10 «Качество данных»

Пятый модуль нового контура (`docs/tasks/marketplace-profit-pipeline/stages/stage-7.md` §7.3).

**Устав.** Причина изменений — сводка качества данных по звеньям «факты → перевод → канон → витрина».
Таблиц и записи нет. Зависимости — только фасады и DTO контрактов `MarketplaceRawFacts`, `MarketplaceOzon`, `MarketplaceWb`,
`MarketplaceOperations`, `MarketplaceEconomics` и подписи кабинетов `Marketplace\Facade\MarketplaceFacade::getConnectionLabels()`
(PHPat `test_marketplace_quality_reads_facades_only`).

- `GET /marketplace/economics/quality` (`DataQualityController`, вкладка рядом с R1/R2, активная компания,
  `ROLE_COMPANY_USER`, модуль `MARKETPLACE`): окно 45 дней до вчера. `DataQualityReportBuilder` — по кабинету
  последние дни фактов / перевода / витрины, дней не переведено, Σ фактов (по переводчику: `MarketplaceRawFacts`
  payload не читает), карантина, канона, витрины и доля нераспределённого; список дней с расхождением по
  звеньям (не переведён, карантин, перевод ≠ канон, канон ≠ витрина). Каналы Ozon и WB — каждый со своим
  переводчиком, ресурсом фактов (WB — отчёт о продажах) и каноном канала. Гейты — в модулях звеньев.

## Модуль MarketplaceRawFacts

### MarketplaceRawFacts: приём фактов из сервисов

Первый модуль нового контура данных маркетплейсов (`docs/tasks/marketplace-profit-pipeline`).

**Устав.** Причина изменений — контракт и транспорт фактов. Модуль хранит записи источника как
есть и ведёт ревизии периодов. В модуле не должно быть: имён каналов и маркетплейсов, разбора
`payload`, категорий, сумм, листингов, операций ОПиУ, обращений к провайдерам. Ресурс — непрозрачная
строка. Внешняя зависимость одна — фасад `ServiceGateway` (гейт
`ModuleBoundaryRules::test_marketplace_raw_facts_knows_neither_channels_nor_accounting`).

| Таблица | Что | Ключ |
|---|---|---|
| `sf_batch` | журнал пачек сервиса: `applied` / `superseded` / `quarantined` (+ `reason`, `attempts`). У применённой пачки `ref` в `details` хранится время публикации источником в UTC с дробной частью | unique `(service, batch_id)` |
| `sf_period` | текущая ревизия периода кабинета, `fact_count` | unique `(company_id, connection_ref, resource_type, period_key)` |
| `sf_fact` | версии записей: `source_key`, `payload_hash`, `payload` jsonb, `first_revision`, `last_seen_revision` | unique по периоду + `(source_key, payload_hash)` |

- Действующие записи периода: `first_revision <= current_revision <= last_seen_revision`. Строки не
  удаляются и не перезаписываются. Потребитель узнаёт об изменении периода, сравнивая
  `current_revision` со своей обработанной ревизией.
- `PullSourceFactsAction` (команда `app:source-facts:pull`, cron `*/15`) — точка входа и владелец
  транзакций. Две фазы, каждая идемпотентна: загрузка страниц (HTTP вне транзакции, страница — один
  оператор `INSERT … SELECT FROM jsonb_array_elements … ON CONFLICT`) и активация (одна транзакция:
  `sf_period` + `sf_batch`). Ack — после commit. Блокировок нет: монотонность ревизии держит условие
  `WHERE current_revision < EXCLUDED.current_revision` в самом операторе.
- Ревизия не новее текущей — `superseded`, подтверждается без применения. Нет активного подключения
  или ответ страницы не по контракту — `quarantined`: пачка **не** подтверждается и приходит снова;
  `error` в журнал — один на прогон и только о новых пачках. Сервис недоступен — прогон прерван,
  WARNING, повтор по расписанию.
- Приём охватывает все действительные подключения, без rollout-списка компаний.

- Гейт `app:source-facts:health-check` (cron 09:10 МСК): пачки в карантине или поток
  (кабинет × ресурс) без применённых пачек дольше 36 ч — `error`, exit 1. Период `ref` обновляется при изменении содержимого и исключён из проверки свежести.
- `MarketplaceRawFactsFacadeInterface` (только чтение, для переводчиков каналов): `periods(resourceType,
  ?companyId)` — периоды с текущей ревизией, всех компаний (переводчик, гейт) или одной (экран R10); `activeFacts(companyId, connectionRef, resourceType,
  periodKey)` — действующие записи периода (`SourceFactRecord`: `source_key`, `payload`), `activeFactsInRange(companyId,
  resourceType, fromKey, toKey)` — то же для периодов диапазона всех кабинетов компании одним запросом (`SourcePeriodFact`), а
  `latestReferenceFacts(resourceType)` — записи непустого общего справочника (`ref`) с самым поздним `created_at` источника. Выбор снимка и чтение его записей выполняются одним запросом. Модуль в
  `MODULES_WITH_FACADE`: внутренние слои закрыты.

## Модуль MarketplaceSalesPlan

### MarketplaceSalesPlan: план продаж маркетплейсов

Модуль задачи `docs/tasks/marketplace-sales-plan`.

**Устав.** Причина изменений — план продаж маркетплейсов по дням заказа и его сравнение с фактом.
В модуле не должно быть: денег канона, статей ОПиУ, чтения фактов `MarketplaceRawFacts`, легаси-заказов
`Ingestion`. Зависимости — `Marketplace\Facade` (листинги, теги, себестоимость) и
`MarketplaceOrdersFacadeInterface` (когорты факта); гейт
`ModuleBoundaryRules::test_marketplace_sales_plan_reads_only_facades`.

| Таблица | Что | Ключ |
|---|---|---|
| `msp_plan_day` | план листинга на день заказа: `sales_qty` (1–100 000; строка с нулём не хранится; чек и себестоимость единицы — до 10 млн ₽, чтобы суммы отчёта не выходили за int64), `sales_amount_minor` (продажи до СПП, копейки), `cost_amount_minor` (себестоимость продаж, копейки), `channel` (`ozon` / `wildberries` — маркетплейс листинга при записи) | `uniq_msp_plan_day_cell (company_id, listing_id, plan_date)` |

- Запись — только DBAL через `SalesPlanWriter` (upsert ячейки, количество 0 удаляет строку) внутри
  транзакции точки входа, первым — `pg_advisory_xact_lock('msp_plan:' || company_id)`.
- `FillSalesPlanMonthAction` — точка входа, коммитит сама: месяц выбранных листингов, продажи месяца
  раскладываются по дням (`MonthSpread`: день `i` из `N` — `floor((i+1)·Q/N) − floor(i·Q/N)`), каждый день
  месяца перезаписывается. Себестоимость не задана — цена листинга на первый день месяца
  (`MarketplaceFacade::getCostPricesForListingsOnDate`), без цены — 0. Листинг не своей компании или не
  Ozon/WB отклоняет всю пачку (`InvalidSalesPlanException`).
- `ImportSalesPlanAction` — точка входа, коммитит сама: файл по дням (`SalesPlanXlsxReader`, до 60 000 строк,
  колонки по заголовку). Без отпечатка — предпросмотр, с отпечатком — применение под блокировкой, план
  пересчитывается и сверяется (`SalesPlanImportOutdatedException`; пустой план при несовпадении — уже
  применён). Пустые «Продажи, шт» — строка ничего не меняет, 0 — удалить день; дни вне файла не меняются;
  строки с ошибкой пропускаются и показываются.

- `SaveSalesPlanDaysAction` — точка входа «Сохранить дни» панели: дни месяца одного листинга через
  `ImportSalesPlanAction` (предпросмотр, при ошибке ничего не пишется, затем применение с отпечатком). Пусто
  или 0 — убрать день, чек и себестоимость единицы — одни на месяц, дни вне месяца не трогаются. День,
  изменённый другим после открытия панели, — `SalesPlanConflictException`; изменённые продажи месяца — отказ:
  их пишет «Разложить по дням».

Экран — меню «Маркетплейсы» → «План-Факт» (доступ — модуль `MARKETPLACE`; чтение — `MARKETPLACE_READ`,
запись — `MARKETPLACE_WRITE`). Страницы `GET /marketplace/sales-plan` (`marketplace_sales_plan_report`) и
`GET /marketplace/sales-plan/plan` (`marketplace_sales_plan_plan`) — оболочки React-островов
`marketplace-sales-plan-report` и `marketplace-sales-plan-plan` (`assets/react/modules/marketplace-sales-plan`):
отдают только пропсы, фильтры и открытую панель (`?edit=<листинг>`) остров держит в адресе. Прежняя ссылка
«РнП» `?format=xlsx` перенаправляет на экспорт API. Данные — `/api/marketplace-sales-plan`, схемы — OpenAPI,
тег «Marketplace Sales Plan»; суммы — рубли десятичной строкой:

| Маршрут | Что |
|---|---|
| `GET /report` | «РнП» (`SalesPlanFactBuilder`): период (по умолчанию текущий месяц, до 366 дней), вид «Динамика» (дни, ISO-недели, месяцы; все строки сразу) или «Товары» (страницы по `limit`, сортировка по числовым колонкам), маркетплейс, поиск, теги, SKU (`skus[]` = `канал:SKU`, до 500, все размеры SKU) |
| `GET /report/export` | тот же вид файлом xlsx |
| `GET /report/skus` | варианты фильтра «SKU» (`SalesPlanPageBuilder::skuOptions`): активные листинги Ozon/WB и листинги с планом за период |
| `GET /plan` | итоги месяца по листингам (активные Ozon/WB и листинги с планом), фильтр месяц / маркетплейс / поиск / теги; итог — по всему отбору |
| `GET /plan/export` | xlsx «листинг × день месяца» с текущим планом, до 60 000 строк |
| `GET /plan/listings/{id}` | боковая панель: план месяца листинга и дни с планом и фактом (`SalesPlanFactFilter::$listingId`); листинг ищется среди строк компании, иначе 404 |
| `GET /plan/listings/{id}/base` | «Подставить»: факт месяца-основы — шт и средний чек (12 месяцев до месяца плана, не позже прошлого) — и цена листинга на 1-е число месяца плана (`SalesPlanBaseMonth`); ничего не пишет |
| `POST /plan/fill` | «Заполнить месяц»: отмеченные листинги или все по фильтру → `FillSalesPlanMonthAction`; из панели — «Разложить по дням» одного листинга |
| `POST /plan/listings/{id}/days` | «Сохранить дни» → `SaveSalesPlanDaysAction` |
| `POST /plan/import` → `POST /plan/import/apply` | предпросмотр файла без записи → применение с отпечатком |

- POST требует заголовок `X-CSRF-Token` (токен `marketplace_sales_plan`, `SalesPlanApiCsrfListener`), иначе 403
  `invalid_csrf`.
- `company` в чтении и в `/plan/fill` — компания, для которой открыта страница: не активная — 409
  `company_changed`; остальные записи сверяет общий `StalePageWriteSubscriber` по `X-Page-Company`. Остальные ошибки (`SalesPlanExceptionListener`): 409 `plan_changed`, 404
  `listing_not_found`, 422 `invalid_sales_plan`, `page_out_of_range`, `validation_failed`.

«РнП» — только чтение:
- План — `msp_plan_day` (по дням — `SalesPlanQuery::dailyTotals`, по товарам — `totalsByListing`). Факт —
  `MarketplaceOrdersFacadeInterface::cohortRows()`: строка когорты находит листинг по SKU и размеру
  (`ListingMatcher`: пустой размер Ozon — первый листинг SKU; иначе тот же размер, кириллические двойники —
  латиница; не нашёлся, но листинг у карточки один — он). Не нашла — строка «Без листинга» канала; при
  поиске и тегах её нет. Итог = сумма строк = сумма когорт периода под фильтром.
- Себестоимость факта — продано × цена листинга на день заказа (`getCostPricesForListingsOnDate`, запрос на
  каждый день с продажами); без цены и у продаж «Без листинга» — 0 и пометка «нет себестоимости» у строки,
  периода «Динамики» и итога.
- Формулы (`PlanFactCell`): отклонение = факт − план; выполнение = факт / план с одним знаком, при плане 0 —
  «—»; средний чек = сумма / шт; валовая прибыль = сумма − себестоимость. «К дате» — по вчера включительно.
- Когорта дня дозревает 30 дней (`CohortMaturity`), период — пока дозревает его последний день; провал
  (< 90 %) подсвечивается только у закрытых строк с полным фактом. Период раньше первого дня факта
  (`coverage()`; маркетплейс без факта — только если в выборке есть его план) или с днём без перевода
  (`gaps()`) — пометка «факт неполный» и предупреждение над таблицей.
- Заказано, в пути, отменено — справочно, только Ozon.

Таблицы обеих вкладок — классы «Экономики SKU» (`me-sku-table`, ширины 72 / 112 px), шапка «РнП» в два
уровня: группа → короткая подпись, полное название в `title`; колонка товара закреплена (`.msp-table`, 240 px).

## Модуль MarketplaceWb

### MarketplaceWb: переводчик WB

Модуль нового контура (этап 8.3, `stages/stage-8.md`), устроен как `MarketplaceOzon`.

**Устав.** Причина изменений — WB (поля детального отчёта, причины удержаний, баланс продавца). Модуль переводит строки
`wb.finance.sales-report.daily` и кампании `wb.ads.daily` из `MarketplaceRawFacts` в канон (канал `wildberries`)
и показывает баланс продавца по снимкам `wb.finance.balance`. В модуле не должно быть:
правил Ozon, статей ОПиУ, экономики, обращений к API WB, зависимости от легаси WB (`Marketplace/Wildberries`,
`Ingestion`, `MarketplaceAds`). Зависимости — только фасады `MarketplaceRawFacts`, `MarketplaceOperations`,
`Marketplace` (листинги) (гейт `ModuleBoundaryRules::test_marketplace_wb_uses_only_facades`).

| Таблица | Что | Ключ |
|---|---|---|
| `mwb_source_type` | решение по коду WB: `kind` или `pending`, название, где встретился впервые (`ai_draft` — черновик ИИ) | `source_type` |
| `mwb_day` | переведённый день: ревизия фактов отчёта и рекламы (`ads_revision`, 0 — без рекламы), версия правил, `total_minor` (Σ компонентов без справочных) = `canon_minor` + `quarantine_minor`, операции без листинга | `(company_id, connection_ref, operation_date)` |
| `mwb_quarantine` | компоненты с кодом без решения: сумма, число строк, до 20 ссылок на факты | `(company_id, connection_ref, operation_date, source_type)` |

- Правила строки — `SalesReportTranslator` (таблица в `stage-8.md`, 8.3): `wb:field:*` и `wb:calc:*` — вид
  задаёт переводчик или `WbSourceTypeSeed`; `wb:deduction:{причина}` (без номера документа и месяца) и
  `wb:payout:{операция}` — справочник или решение администратора. Знаки — как в источнике; итог строки без
  справочных = `±forPay` + поля затрат. Справочно (`CascadeLevel::INFO`): `spp`, `ads_settlement`.
- Деньги, которые правила не читают, — `wb:unread:{поле}` / `wb:unread:docTypeName:{тип}`: новое денежное поле
  отчёта, незнакомый тип документа с выплатой, `ppvzReward` под незнакомым названием операции. Всегда карантин;
  подтвердить код и запросить черновик ИИ нельзя — нужна правка `SalesReportTranslator`. Новое название операции с
  деньгами в известном поле кода не создаёт: вид — по полю.
- Листинг — `nmId` + `techSize` (`findListingsByMarketplaceSkus` отдаёт `size`; размеры сравниваются без
  регистра и кириллических двойников латиницы); у `nmId` один листинг — он. Размера в строке нет (возмещение
  логистики, реклама по nmId) — сумма остаётся на артикуле: по его размерам пропорционально проданным за день
  штукам, без продаж — поровну (ключ `wb_size_sales_share`, у рекламы — `ads_statistics_share`). Известный
  размер без листинга — операция без SKU (`unresolved`).
- Реклама — `AdsDayTranslator`: кампания дня → `ads_cpc` = −Σ `expenses[].updSum`, по nmId пропорционально
  Σ `statistics…nms[].sum` (наибольший остаток, ключ `ads_statistics_share`), нет весов — без SKU; nmId с
  несколькими листингами — по размерам, как строка без размера. Код `wb:ads:campaign`. Удержание «WB Продвижение» в отчёте — справочное
  (`ads_settlement`), иначе реклама дважды. Справочность итогов дня — по итоговому виду (сид, решение), не по виду компонента. Новая ревизия рекламы дня — день переводится заново.
- `app:marketplace-wb:translate` (cron `7-59/15`, `--relink` 06:58) — точка входа и владелец транзакций:
  день — одна транзакция, `TranslateWbDayAction` → `replaceDay` + карантин + `mwb_day`. Все кабинеты WB
  с фактами, без переключателя.
- Гейт `app:marketplace-wb:health-check` (cron 09:25 МСК): то же, что у Ozon (код без решения > 24 ч, непереведённый
  день, канон ≠ перевод за 45 дней, кабинет старше D−2), по всем кабинетам.
- Решение — `/admin/marketplace/wb-source-types` (`ROLE_ADMIN`), `ConfirmWbSourceTypeAction` — один `UPDATE`
  только для кода без решения. Черновик ИИ — `RequestWbSourceTypeDraftsAction` в конце прогона перевода
  (задача `marketplace_source_type_draft`, канал `wb`, от компании платформы, ключ повтора — код; как у Ozon),
  ответ — `WbSourceTypeDraftConsumer` → `mwb_source_type.ai_draft`; экран показывает черновик и выбирает его
  вид заранее (вид из `WbSourceTypeSeed::SUGGESTED` важнее).
- `MarketplaceWbFacadeInterface::dayStates(companyId, from, to): list<WbDayState>` — переведённые дни
  (ревизия фактов отчёта, актуальность правил, `total` / `canon` / `quarantine`) для экрана R10. Только чтение.
- Экран «Баланс WB» `/marketplace/wb/balance` (`WbBalanceController`, `MARKETPLACE_READ`): снимки
  `wb.finance.balance` за 30 дней по сегодня (`WbBalanceQuery`). Баланс и «к выводу» — последний снимок
  (`balance.current`, `balance.for_withdraw`, минус — долг продавца), ниже история снимков. WB отдаёт только баланс
  «сейчас»: wb-fetcher снимает его в начале дня и повторно после 21:00 МСК (запись дня — последний снимок); дат
  выплат и прогноза нет. Только чтение, своих таблиц нет.

## Модуль Mcp

### Пользовательский MCP (`src/Mcp`)

- `/mcp` использует отдельный stateless firewall и OAuth Authorization Code с PKCE S256. Выдача согласия и отзыв подключений проходят в обычной сессии кабинета. Внешние вызовы используют только bearer-токен, выданный для канонического ресурса `/mcp`.
- Пользователь выбирает одну собственную компанию при выдаче согласия. Запросы фильтруются актуальными финансовыми правами и статусом подписки. При `NONE` доступ закрыт. Разрешение на черновики выдаётся отдельно. Отзыв применяется к подключению, его access и refresh токенам.
- MCP-каталог публикует `list_reference_items`, `list_cash_transactions` и `create_cash_draft` по схемам `site/contracts/mcp/v1`. Инструменты работают через DTO Cash и CashFacade. Сессии старой ревизии протокола и лимиты хранятся в Redis. Современная ревизия проверяет полномочия на каждом вызове.
- Черновик связывает компанию, владельца, подключение и внешний ID. Подтверждение из раздела ДДС создаёт фактическую операцию с `importSource=mcp`. Повтор создания сверяется с исходными параметрами и возвращает прежний ID и текущий статус.
- В аудит канала `mcp` передаются ID вызова, ID подключения, код результата и длительность. Настройка стенда и клиентов описана в [инструкции](docs/tasks/mcp-cash/oauth.md).

## Модуль MoySklad

`MoySkladFacade::balanceSync` отдаёт по подключению последний снимок на московскую дату и результат его оценки при текущих настройках. `balanceHistory` возвращает последние 20 прогонов с количеством попыток. `retryBalance` передаёт свежий завершённый снимок с ошибкой существующему обработчику при активном подключении и включённой записи.

### MoySklad: подключение и проверка доступа

`ProductSnapshot` / `VariantSnapshot` и сущности каталога хранят `barcodes`:
`null` — не загружено, `[]` — загружен пустой список; значения строковые,
без изменения регистра и ведущих нулей. Формат JSON API: список одноэлементных
объектов ean8/ean13/code128/gtin/upc.
`MarketplaceFacade::getListingBarcodesByIds(companyId, listingIds)` принимает
до100 ID, возвращает listingId → list<string>, чужие ID исключены.
`MarketplaceFacade::getListingIdsByBarcodes(companyId, barcodes≤5000, excludeMarketplace)` —
листинги других площадок компании с теми же штрихкодами: barcode → list<listingId>.
`MappingSettingsQuery::get(companyId, connectionId, marketplace)` возвращает
`MappingSettings(wbTrailingW, version)`; preset по умолчанию выключен.
Настройки изолированы составным ключом company/connection/marketplace.


Автомаппинг identity_package_v4 использует `AutomaticListingMappingPolicy`. Правила по силе
(меньше — сильнее): 1 `exact_barcode`; 2 `linked_barcode` — штрихкод листинга совпал со
штрихкодом листинга другой площадки, уже связанного с позицией; 3 `direct_article`,
`parent_article_size` (размер по явно выбранному ID характеристики), `exact_code`,
`wb_article_alias`; 4 `article_size` — article позиции = article листинга + `-`/`_`/пробел +
размер; 5 `name_size` — у позиций без модификаций с тем же article размер — первый токен в
скобках названия. Размер нормализуется: регистр, пробелы, кириллица, совпадающая по начертанию
с латиницей (`CYRILLIC_AS_LATIN`). Собственный штрихкод решает сам; при уровне 2 любая другая
найденная позиция — AMBIGUOUS; при 3–5 несколько позиций — AMBIGUOUS, если ровно одна не
связана уже с каким-либо листингом (`linkedElsewhere`, приоритет связанной). Штрихкоды есть у
листинга и позиции и не пересекаются → `BARCODE_CONFLICT` (артикул не перебивает). Одна позиция
может быть целью многих листингов разных площадок. `name_size` предлагается, но принимается
только отмеченными строками: «Принять все» (scope report) и автоприменение (cabinet) его
пропускают (`AutomaticMappingDecision::requiresManualAcceptance`). Признаки linked* в JSON решения
не пишутся. Комплектация проверяется для выбранной позиции (`packageNeedsReview`): штуки в названиях
разные, несколько или указаны только с одной стороны; объём (мл/л) или вес (г/кг) указан с обеих
сторон и ни одно значение не совпало. Отсутствие количества или меры с обеих сторон — не расхождение.
Нормализуется только краевой ASCII whitespace, регистр/нули/NBSP сохраняются.
`AutomaticMappingCandidatesQuery` одним scoped SQL получает максимум50 целей
на листинг (до100 листингов); truncation, неразрешимые размеры и спорная комплектация запрещают READY.
Архивные дубли участвуют в неоднозначности, parent с детьми не является leaf.
`AutomaticMappingPreviewQuery` обрабатывает только текущие25 листингов через
MarketplaceFacade; существующие ревизии, включая clear, не предлагаются.
`MappingCharacteristicsQuery` выдаёт по20 непрозрачных ID из локального JSONB.
Никакой записи и внешнего HTTP в этих Query нет.
Guard (`AutomaticMappingGuard`) фиксирует версию `identity_package_v4`, source/candidate
fingerprints, выбранный opaque characteristic ID и previewId (для пакета — его id).
Guarded order writer'а: connection
FOR SHARE → mapping advisory → accepted replay → catalog try-lock → source
FOR UPDATE + barcodes FOR SHARE через MarketplaceFacade → recompute policy/candidates → target lock
→ append/flush/commit. Общий `MoySkladCatalogLock` использует прежний session
ключ `moysklad-catalog`/connectionId в SyncCatalogAction и writer; освобождение
во внешнем finally после wrapInTransaction, занятость409 без закрытия EM.
Facade `lockListingMetaForExternalMapping(companyId, listingId)` блокирует родительский listing FOR UPDATE (защита FK INSERT) и существующие barcodes FOR SHARE (защита transfer/delete), требует
caller transaction, возвращает свежий DBAL DTO, не Entity из identity map.
Audit listing_snapshot.autoMapping хранит origin/preview/rule/fingerprint/
characteristic/matchedRules. Replay проверяет полный payload и guard прежде
новой валидации каталога, поэтому не восстанавливает последующий manual clear.
SyncCatalogAction сначала берёт отдельный session import-intent lock
`moysklad-catalog-sync`/connectionId: другой настоящий import→skip без retry.
Затем shared catalog lock; его занятость auto writer→существующий `temporary`
и штатный Handler retry. Оба lock освобождаются finally; duplicate-sync
контракт и текст UI сохранены. Auto
source/target lock wait ограничен LOCAL lock_timeout2s. Manual snapshot не
наследует autoMapping прежней ревизии при отсутствующем source.
Массовое принятие предложений — раздел «MoySklad: пакеты принятия предложений».


Legacy UI маппинга размещён в `templates/moy_sklad/mappings/` под общим
`moy_sklad/layout.html.twig`: отдельные вкладки Ozon и Wildberries используют
Tabler и существующие partials вкладок, пагинации и подтверждения. Нового
React/Vite entry нет. `/moy-sklad/mappings/{ozon|wildberries}` показывает
пустое состояние, перенаправляет в единственное подключение либо предлагает
выбор подключения с пагинацией по 20. Внутри подключения
`/moy-sklad/connections/{connectionId}/mappings/{marketplace}` выводит 25
листингов, локальный поиск до 100 символов и batched текущие связи.
`/{listingId}/edit` обслуживает GET/POST назначения и снятия, а
`/{listingId}/history` — историю по 20 ревизий. Вкладки сохраняют подключение.

Чтение требует `MARKETPLACE_READ`, изменение — `MARKETPLACE_WRITE`, активная
компания определяется сервером. POST сначала проверяет ручной CSRF, затем
`MoySkladListingMappingType` с явным набором ChoiceType: подсказки, текущая
страница поиска и сохранённая позиция. Чужая/неизвестная позиция возвращает
404, своя вне показанных вариантов — 422; CAS-конфликт — 409, успех — 303.
Поиск и переходы страниц сохраняют expectedRevision/requestId формы. Снятие
связи имеет отдельную форму без target и noscript fallback; удалённый листинг
доступен по сохранённому snapshot для истории и снятия связи.

Хранение внешнего маппинга — `MoySkladListingMappingRevision`, отдельная от
Catalog история в `moysklad_listing_mapping_revisions`. Ключ связи:
companyId/connectionId/listingId, порядок — revision, операции set/clear.
SET содержит ровно один внешний UUID product/variant своего подключения;
CLEAR — без цели. Составные FK, unique revision/requestId и CHECK защищают
tenant и форму записи. Ревизия хранит expectedRevision, actorUserId, время UTC
и серверные снимки листинга/цели. Repository только append/tenant lookup,
без flush; текущая связь — последняя revision, не изменяемая строка.
Миграция Version20261115153000 создаёт пустую таблицу; down отказывает,
если история не пуста.

`ChangeListingMappingAction(ChangeListingMappingCommand): ListingMappingState`
владеет wrapInTransaction и append ревизии. UUID/CAS/requestId проверяются до
записи, accepted request возвращает прежнюю ревизию. Порядок блокировок:
connection FOR SHARE → advisory xact mapping key → product FOR UPDATE либо
variant parent FOR SHARE → variant FOR SHARE. Сильный lock product исключает
одновременный INSERT дочерней модификации до commit. No-op не пишет ревизию;
stale CAS и reuse requestId с другим payload дают доменный конфликт.
Новая цель требует активного привязанного подключения и completed курсоров
product/variant; временный HTTP-check failure не отменяет локальный каталог.
CLEAR доступен при выключенном подключении и отсутствующем исходном листинге,
но только по своей существующей истории.

`MoySkladCatalogTargetsQuery` читает локальные product/variant и родителей:
поиск/подсказки 20 строк, точный trim(article) без смены регистра и ведущих нулей,
никакого автоматического назначения. `findMany` использует UUID IN по типам,
а не поиск по строковой конкатенации UUID. `MoySkladListingMappingsQuery`
возвращает current batch до 100 IDs и history по 20; metadata листингов читает
через MarketplaceFacade. Архив/появление вариантов/потеря листинга меняют
вычисленный статус на needs_review, а не историю или Catalog mapping.

Legacy Twig/Tabler UI: `/moy-sklad/connections`, права `MARKETPLACE_READ/WRITE`.
`MoySkladConnection` сохраняет неизменяемый `companyId`, nullable глобально уникальный
`accountId`, зашифрованные access/refresh payloads (Shared EncryptedPayload),
`checkStatus`, `lastCheckedAt`, `lastSuccessfulCheckAt`, Doctrine optimistic `version`.
Старые записи UNVERIFIED независимо от `isActive`; accountId связывается только после
успешной проверки пользовательского Bearer через GET `/context/employee`.
`ConnectionCheckStatus`: UNVERIFIED, CONNECTED, INVALID_TOKEN, FORBIDDEN,
TARIFF_RESTRICTED, UNSUPPORTED_TOKEN, RATE_LIMITED, UNAVAILABLE, INVALID_RESPONSE.
Включение отдельно от проверки; транспортная ошибка не означает истечение токена.
`ManageMoySkladConnectionAction` управляет tenant-scoped create/edit/check/replace-token/
disable/enable/delete, HTTP вне транзакции, версия проверяется перед сохранением.
Повторный аккаунт отклоняется DB constraint без раскрытия чужой компании.
`ConnectionTokenCodec` использует Shared encryption; новые секреты только encrypted,
legacy fallback доступен лишь codec до одобренного переноса. Страница и profiler секреты не получают.
Финансовые преобразования и публичный интеграционный API отсутствуют.

Первый входящий поток хранит контрагентов только в `MoySklad`:
`MoySkladCounterparty` (`companyId`, `connectionId`, внешний UUID,
нормализованные реквизиты, `archived`, время источника и загрузки),
`MoySkladSyncCursor` (последний успешный полный проход для подключения и типа)
и `MoySkladSyncRun` (статус, счётчики, безопасная категория ошибки). Уникальность
контрагента — `(connection_id, external_id)`, курсора —
`(connection_id, entity_type)`; репозитории требуют `companyId` во всех
запросах. Составные FK `(company_id, connection_id)` от всех трёх таблиц
запрещают смешивать компании и удалять подключение с данными.
`MoySkladConnection.lastSyncAt` не служит курсором этого потока. Контракт
загрузки и границы будущих потоков — `docs/tasks/moysklad-data-sync/stage-0.md`
(PR #2493 до слияния документации).

`MoySkladClient::fetchCounterpartyPage` читает активные и архивные страницы;
`CounterpartyPageParser` проверяет аккаунт, архив и обязательные поля. Фоновый
`SyncCounterpartiesAction` вызывается сообщением `SyncCounterpartiesMessage`
на `async_sync`: session advisory lock защищает пару подключение/тип, каждая
страница атомарна, а cursor обновляется только вместе с успешным полным
проходом. Временные и 429 ошибки получают максимум три отложенных повтора;
другие безопасные категории записываются в `MoySkladSyncRun` без тела ответа.
Страница подключений отправляет ручной запуск только с `MARKETPLACE_WRITE`,
активной компанией и CSRF; `MoySkladSyncStatusQuery` читает
последние статусы, до пяти записей истории и cursor пачкой для карточек
текущей страницы.

Следующий входящий поток хранит `MoySkladProduct` и `MoySkladVariant` только
в модуле MoySklad. У обоих отдельная уникальность `(connection_id, external_id)`;
вариант имеет FK `(company_id, connection_id, product_external_id)` на товар
того же подключения. Сохраняются идентичность, имя, коды, архив, время источника
и загрузки; у товара `variantsCount`, у модификации нормализованные характеристики.
Цены, налоги, остатки и сырой ответ API не сохраняются. Полный проход каждого
типа получает собственный `MoySkladSyncCursor`/`MoySkladSyncRun`; отсутствие
записи в частичной выборке не удаляет её. Внешние модули пока не читают эти
таблицы напрямую; будущий доступ организуется через Facade.

`SyncCatalogAction` по сообщению `SyncCatalogMessage` (`async_sync`) сначала
выполняет полный проход товаров, затем модификаций, включая отдельные выборки
активных и архивных строк. Блокировка на подключение не допускает параллельных
проходов каталога. Каждая страница записывается транзакционно с upsert по
внешнему UUID; курсор соответствующего типа обновляется только после обеих
выборок. `MoySkladClient::fetchCatalogPage` проверяет форму страницы и
классифицирует ошибки, а `CatalogPageParser` проверяет аккаунт, архив,
ссылку товара и характеристики. `SyncCatalogHandler` повторяет 429 и временные
ошибки не более трёх раз; журнал и статус содержат только безопасную
категорию. Сортировка `id,asc` модификаций проверяется на каждой странице;
живого непустого ответа модификации пока нет, поэтому гарантия порядка API
остаётся открытой для отдельной проверки.

Страница подключений показывает последние запуски, курсоры и историю отдельно
для контрагентов, товаров и модификаций. `MoySkladSyncStatusQuery`
принимает тип сущности и читает статусы всех подключений на текущей странице
пакетом, с фильтром `companyId`. Ручной POST запуска каталога требует
`MARKETPLACE_WRITE`, активную компанию, подтверждённое подключение и CSRF.
Кнопка повторного запроса остаётся доступной при статусе `running`, чтобы
восстановить запуск после падения worker; advisory lock пропускает повтор,
если загрузка фактически ещё идёт.

Поток остатков хранит склады и неизменяемые снимки только в модуле MoySklad.
`MoySkladStore` имеет уникальность `(connection_id, external_id)` и содержит
идентичность, имя, коды, путь, архив и время источника/загрузки.
`MoySkladStockSnapshot` проходит состояния `building → completed|failed`;
читатели выбирают только последний `completed`. Каждая
`MoySkladStockSnapshotLine` ссылается на склад и ровно на один импортированный
товар или модификацию того же tenant и подключения через составные FK. Исходные
`stock`, `reserve`, `inTransit` хранятся как `numeric(30,10)` без вычислений.
Снимок публикуется только после полного прохода `/report/stock/bystore`; сбой
оставляет предыдущий completed снимок доступным. Записи Inventory не создаются.
Триггер БД разрешает вставку, обновление и удаление строк только пока снимок
имеет статус `building`, поэтому опубликованные и failed снимки неизменяемы.
Контракт источника и ограничения полноты описаны в
`docs/tasks/moysklad-stock-sync/stock-api-contract.md`.

`SyncStockSnapshotAction` держит session advisory lock на подключение и
последовательно запускает `StoreSyncRunner`, затем `StockSnapshotRunner`.
Первый выполняет отдельные active/archived проходы `/entity/store` и завершает
собственные `store` run/cursor до загрузки остатков. Второй создаёт новый
`building` snapshot, пишет каждую страницу `/report/stock/bystore` в отдельной
транзакции и атомарно завершает `stock` run/cursor/snapshot только после
проверки стабильного `meta.size`, уникальности assortment и полного количества
строк отчёта. HTTP выполняется вне транзакций; unknown store/product/variant и
source drift считаются временными ошибками. `SyncStockSnapshotMessage` идёт на
`async_sync`, вручную перепланирует только `rate_limited`/`temporary` до трёх
раз с bounded exponential backoff; permanent категории не ретраятся.
Ручной `POST /moy-sklad/connections/{id}/sync-stock` требует
`MARKETPLACE_WRITE`, активную компанию, UUID/CSRF и tenant-scoped lookup, затем
отправляет только `companyId` и `connectionId`. `MoySkladSyncStatusQuery`
пакетно читает `store`/`stock` runs, cursors и пять последних запусков для
подключений текущей страницы; отдельный batch-запрос выбирает только последний
`completed` снимок и считает его строки. Более новый `building` или `failed`
снимок не скрывает предыдущий опубликованный.

### MoySklad: identity/package mapping v2

`AutomaticListingMappingPolicy` объединяет direct_article, parent_article_size,
exact_code, wb_article_alias и exact_barcode. Только WB preset удаляет один
конечный W/w; регистр/нули не меняются. `forListings(companyId, connectionId,
listings<=100, barcodeMap, wbTrailingW)` получает bounded union кандидатов,
включая архивные; `AutomaticMappingDecision` хранит кандидатов и matchedRules.
`identity_package_v2` fingerprint включает source name/barcodes/settings;
Guard также содержит fingerprint полного решения/кандидатов. Writer повторяет
выбор внутри существующих блокировок и проверяет оба fingerprint. Настройки
меняются только под exclusive connection lock, конфликтующим с writer SHARE.
`quantities()` извлекает явно указанные целые шт/шт./штук/штуки/штука;
неизвестное количество не равно одному; разные/неоднозначные запрещают READY.
`moysklad_mapping_package_reviews` хранит actor/time и отдельные source/target
fingerprints, scoped company/connection/listing/revision. Ручной спорный SET
требует явного подтверждения и актуального packageReviewFingerprint. Повторное
подтверждение текущей связи не создаёт новую ревизию назначения. Query сверяет
подтверждения с текущими данными и показывает package_review, сохраняя target.

### MoySklad: диагностика кабинета

`DiagnoseMappingsMessage(companyId, connectionId, marketplace, runId,
sizeCharacteristicId)` идёт в существующий async_pipeline. Постановка сообщения
не меняет БД; Handler создаёт run. Один delivery обходит keyset listing ID
пакетами <=100; результаты, счётчики и cursor коммитятся вместе. Повтор delivery
продолжает cursor, unique(company,run,listing) исключает дубли. Session advisory
lock диагностики сериализует одинаковый scope, не блокируя импорт каталога.
Ошибка сохраняется после rollback отдельно; retry возобновляет тот же run.
`moysklad_mapping_diagnostic_runs/rows` хранят время, версию правил/настроек,
input fingerprint, прогресс/счётчики и ограниченные кандидаты каждой строки.
`MarketplaceFacade::getListingsAfterForExternalMapping(companyId, marketplace,
afterId, limit<=100)` — стабильный keyset, возвращает list<ListingMetaDTO>.
`getExternalMappingSourceVersion(companyId, marketplace)` возвращает
ExternalMappingSourceVersion(fingerprint,total) по источникам и barcode sets.
`MappingDiagnosticsQuery::inputVersion` объединяет этот fingerprint с каталогом,
готовностью подключения, настройками, ревизиями и подтверждениями. Сверка идёт
при инициализации, перед публикацией завершённого отчёта и при его чтении.
Между пакетами используется сохранённый total; версия правил проверяется всегда. Изменения во время
расчёта → stale run, который не заменяет предыдущий completed. Незавершённый
или failed run также не заменяет его. `page` выдаёт по25 сохранённых строк с
фильтрами status/reason/manualReview; причины — MappingDiagnosticReason.
`AutomaticMappingPreviewQuery::evaluate` — единый evaluator preview/diagnosis;
SQL отчёта фильтрует сохранённые причины, не повторяет правила сопоставления.
При completed сохраняются подробные строки только этого отчёта внутри scope;
старые headers остаются для audit, потерявшие partial rows failed/running
запуски становятся stale и не могут возобновить старый cursor. Stale run удаляет
свои строки, не затрагивая последний completed. При уже running POST не ставит
ещё один запуск; конфликт параметров существующего runId не ретраится.
Автопересчёт: `MappingDiagnosticsRefresher::refreshIfStale(companyId, connectionId,
marketplace)` ставит запуск, если подключение активно и completed-отчёта нет (при
листингах > 0) или его input fingerprint не совпадает с текущим. runId = UUIDv5(scope,
характеристика последнего completed, fingerprint, id последнего completed) — повтор для тех
же данных попадает в тот же run; тот же failed повторяется не чаще раза в час, running
старше часа переотправляется с тем же runId (resume cursor). Вызывают: страница маппинга
при устаревшем/отсутствующем отчёте, конец пакета и отмены (после commit),
`app:moysklad:mapping-diagnostics:refresh` (*/5). Пока идёт расчёт или пакет, страница
перезагружается сама (`assets/pages/moysklad_mappings.js`); кнопка — «Проверить заново».

### MoySklad: пакеты принятия предложений

`moysklad_mapping_bulk_jobs` / `_items` (DBAL, `MoySkladSchemaExtension`), один активный пакет
или отмена на company/connection/marketplace под `pg_advisory_xact_lock(ms-mapping-bulk)`.
- Запуск: POST `moysklad_mapping_bulk_start` (READ+WRITE+CSRF, scope `report` | `selected` ≤100),
  id пакета — скрытый UUIDv7 формы; повтор с тем же id → тот же пакет и повторный dispatch, другой scope → 422.
  `StartMappingBulkJobAction` снимает строки READY последнего completed отчёта в items (отчёт stale → отказ,
  чужие/не-READY выбранные ID → 422), коммитит и отправляет `ApplyMappingBulkJobMessage` → `async_pipeline`.
- `ApplyMappingBulkJobHandler`: session `pg_try_advisory_lock` на пакет; фазы claim → порции по100 → finalize.
  Каждая строка — свежий evaluator и существующий writer с guard, requestId = UUIDv5(пакет, листинг);
  итог строки и счётчики пакета — одной транзакцией. Изменилось → skipped, `ListingMappingException` → conflict,
  технический сбой → failed и остановка пакета. Scope `cabinet` (только автоприменение) идёт keyset по
  листингам без отчёта, items пишутся по ходу.
- Отмена: POST `moysklad_mapping_bulk_undo` → `UndoMappingBulkJobMessage`; CLEAR только если текущая
  ревизия — созданная пакетом SET, requestId = UUIDv5(пакет, листинг, undo); снятые не предлагаются снова.
- `app:moysklad:mapping-bulk:requeue` (*/10) переотправляет пакеты/отмены без heartbeat >10 мин.
- Автоприменение: `moysklad_mapping_auto_apply` (opt-in в «Параметрах», POST `moysklad_mapping_auto_apply`),
  `app:moysklad:mapping-auto-apply` 05:30 создаёт пакет `cabinet` с id = UUIDv5(scope, дата МСК) от имени
  включившего; без его MARKETPLACE WRITE (`CompanyFacade::userHasModuleAccess`) пакет не создаётся.
- Отчёт пакета: GET `moysklad_mapping_bulk_show`, по25 строк, фильтр по итогу.

### MoySklad: склады → счета Баланса

Страница `moysklad_stores` (`/moy-sklad/connections/{id}/stores`, READ; POST — READ+WRITE+CSRF):
складу назначается счёт актива Баланса или «не учитывать» (`moysklad_store_balance_links`, одна форма на таблицу —
POST `moysklad_store_balance_links`, `SaveStoreBalanceLinksAction` → `SaveStoreBalanceLinkAction`, счёт проверяется через `BalanceFacade::getPostingAccounts`; счёт — одного
подключения и не корреспондирующий, проверка под company advisory-lock);
настройки подключения — корреспондирующий счёт, включено, автор (`moysklad_store_balance_settings`,
`SaveStoreBalanceSettingsAction`: включение требует корр. счёт). Назначения и настройки меняет только
пользователь с `canPostFromSource`; без финансового доступа на чтение счета и суммы Баланса не показываются.
- После completed-снимка `SyncStockSnapshotHandler` отправляет `ValueStoreStocksMessage` → `async_sync`
  (HTTP к МойСклад). `ValueStoreStocksAction` под session advisory-lock подключения, фазы:
  1) себестоимость единиц `report/stock/all?groupBy=variant&filter=stockMode=all` (нет `price` →
  `forbidden`, run `failed`); 2) одной транзакцией заменяет `moysklad_store_valuations` снимка
  (`amount_minor` = Σ round(stock × price) половина от нуля, `unpriced_positions`), дата — МСК начала снимка;
  позиция без строки в отчёте — `missing_positions`, счёт с ней не проводится (явная цена 0 — `unpriced_positions`);
  оценённый снимок повтором не переоценивается, а счета, уже получившие итог этого снимка, не перепроводятся;
  3) если запись включена и подключение активно — проводится только последний completed-снимок подключения
  (более старый → `skipped: superseded`); иначе статус `posting` и по
  каждому счёту сумма складов → `BalanceFacade::setAccountBalanceFromSource` (RUB, ключ UUIDv5(компания,
  подключение, счёт, снимок)), итог счёта-дня — `moysklad_store_balance_postings`
  (`posted|unchanged|skipped|failed`, причина). Нет прав у автора → весь прогон `skipped`, проведённый
  итог дня не затирается. Статус прогона — `moysklad_store_balance_runs` (`valuing|valued|posting|posted|partial|skipped|failed`).
- Handler повторяет `rate_limited`/`temporary` с задержкой до 3 раз; потерю dispatch и зависания
  закрывает `app:moysklad:store-balance:requeue`.
- Порядок блокировок: advisory подключения (оценка) → транзакция Баланса (company → book) на каждый счёт.
- Предложения счёта складу без назначения (только при финансовом чтении): сначала правила по названию
  `Domain/StoreAccountRulePolicy` (коды типового справочника `ACC_INV_*`, «не учитывать»; FBS — без правила),
  иначе ИИ-задача `moysklad_store_account_suggest` (`ai-task/v1` `store_account_suggest_*`, risk medium).
  `RequestStoreAccountSuggestionsAction` — после completed-снимка из `SyncStockSnapshotHandler` (best-effort, сбой → `error`
  в лог, синхронизация не падает): одна задача — один склад, примеры — назначенные склады компании, ключ —
  подключение+склад+`PROMPT_VERSION`+`request_seq` (растёт с каждым новым payload); отпечаток sha256(name, path_name)
  отличает устаревший ответ; примеры — назначенные склады подключения; компания без доступа к ИИ или с исчерпанным
  лимитом — без задач; `requested` дольше часа ставится снова (тот же ключ при том же `payload_hash`), `failed` — новым
  запросом, всего до 3 отправок на название и промпт; `rejected` окончательный; upsert не возвращает `completed` в `requested`.
  Строка `moysklad_store_account_suggestions` пишется до
  постановки (unique `(company_id, ai_task_id)`, FK на склад `CASCADE`); `StoreAccountSuggestionConsumer` пишет ответ
  в транзакции импорта ServiceGateway (`accepted` → `confident`). Ответ на прежнее название не показывается.
  `StoreAccountSuggestions` разрешает код в действующий счёт актива компании; нет счёта — нет предложения.
  Ни предложение, ни ответ ИИ не пишут `moysklad_store_balance_links`.
- Таблица: вкладки `filter` = `todo` (без назначения; по умолчанию, если не пусто; старый `unassigned` = `todo`) |
  `linked` | `excluded` | `all`, по убыванию остатка. Уверенное предложение подставлено в выбор, неуверенное — подсказка.
  Строка шлёт `links[<склад>][target]` ('' / `excluded` / id счёта) и `was` (состояние при показе):
  `SaveStoreBalanceLinksAction` пишет только изменённые, каждую своей транзакцией `SaveStoreBalanceLinkAction(..., expected: was)` —
  под company-lock склад, изменённый после показа, пропускается (`skipped`), повтор той же отправки — успех без записи;
  отказ по складу — `failed`, остальные сохраняются; без права проводить — исключение до первой записи.

### MoySklad: legacy UI качества сопоставления

Scoped POST moysklad_mapping_settings требует MARKETPLACE_READ+WRITE и CSRF;
ChangeMappingSettingsAction меняет WB preset под connection FOR UPDATE,
повтор без изменения значения сохраняет version. Scoped POST
moysklad_mapping_diagnostics_refresh требует READ+WRITE+CSRF и отправляет scalar
DiagnoseMappingsMessage с UUID запроса. UI показывает время/прогресс, последний
completed, stale/failed/empty и status/reason/manualReview filters по25 строк.
Назначение из отчёта — только пакетом (см. ниже) или вручную по строке.
Evidence partial показывает основания, количества в названиях, артикулы,
коды, штрихкоды и конкурентов. Ручной поиск поддерживает точный штрихкод.
Manual SET передаёт явный checkbox и fingerprints показанных источника/целей;
изменившаяся спорная связь требует нового подтверждения. После POST redirect
перечитывает свежий ListingMappingState, включая package review.
Legacy pagination принимает optional pageParam (default page) для независимых
diagnostic/main pagers. Версии назначений/подтверждений учитываются по всему
подключению, чтобы изменение marketplace листинга не скрыло старую ревизию.

## Модуль OneC

При наличии банковских счетов карточка получает money_accounts всех валют через CashFacade::listStatementLinkCandidates с null. Доступны только активные счета своей компании с совпадающей валютой. BankSync передаёт конкретную валюту.

### OneC — подключение баз и приём пакетов

[Выписки 2.0](docs/integrations/onec/bank-statements-v2.md) используют POST `/api/onec/v1/bank-statements` после согласования `statement_schema_version` в рукопожатии. Для конфигураций вне БП 3.0 подключение ограничено этим форматом. Вложенное тело проверяется по `Contract/v2/schema.json` при приёме, `StatementV2` приводит строки к общему формату. Остатки с оборотами, валютой, номером счёта и организацией сверяются между частями. Ключ новых операций onec в компании — base_id:UUID движения, проверяются и прежние UUID. Изменение импортированной суммы, валюты, направления, описания, даты, счёта или потеря допуска к импорту в 2.0 даёт movement_changed без перезаписи ДДС.

Вход из меню — `/onec/documents` (`onec_documents`, FINANCE_READ): ведёт на `onec_data` подключения с самой свежей загрузкой или выбранного в `?connection=`, без подключений — пустой экран.
Экран `onec_data` доступен с FINANCE_READ в пределах активной компании и подключения; это оболочка React-острова `onec-documents` (`assets/react/modules/onec/features/documents`), вкладка, фильтры и открытый счёт — в адресе. Данные — кабинетный API (сессия, FINANCE_READ, `private, no-store`): GET `/api/onec/connections/{id}/invoices` (`status`, `cancelled=1`, `page`), `/invoices/{organization}/{invoice}` и `/statements`; ошибки — `{error: {code, message, fields?}}` из `OneCCabinetExceptionListener`, чужое подключение → 404. `CustomerInvoiceFacade::page()` отдаёт строки страницы (`PAGE_SIZE`), `total` по фильтру и итоги. Итоги до пагинации по валютам, без отменённых и непроведённых. Сверка на дату импорта ведёт в ДДС с фильтром `importSource=onec`.
Карточка подключения `onec_connection_card` — оболочка React-острова `onec-connection` (`features/connection`): состояние, организации, банковские счета, последние пакеты — GET `/api/onec/connections/{id}` (FINANCE_READ). Действия — FINANCE_WRITE: POST `/token` (новый токен отдаётся один раз; путь закрыт от профайлера в `ApiPrivacySubscriber`), POST `/disable`, PUT `/organizations/{guid}/export` (`allowed`), PUT `/bank-accounts/{guid}/link` (`money_account_id`, обязательное поле, `null` снимает привязку; отказ — 422 `link_rejected`). CSRF один на все изменяющие запросы `api_onec_*`: `X-CSRF-Token`, id `onec_api` (`OneCApiCsrfListener`).
Контроль загрузок через GET `/api/onec/v1/imports`, `/{id}` и `/{id}/errors` использует Bearer подключённой базы, id равен package_id. Изоляция по токену, подключению и компании. До 100 причин в import_result первой части. Окончательный сбой WorkerMessageFailedEvent сохраняется без текста исключения и не мешает повторной доставке.
`OneCConnection` принадлежит компании: `string $companyId` (FK `companies ON DELETE CASCADE`), `createdByUserId` — автор только для аудита (`ON DELETE SET NULL`). Генерация токена и запись AuditLog составляют одну транзакцию; AuditLog всегда пишется с `companyId` подключения. Пара (компания, UUID базы) уникальна (`uniq_onec_company_base`). Рукопожатие блокирует строку подключения по хэшу токена, затем атомарно закрепляет базу и обновляет полный справочник `OneCOrganization`. Ключ организации — подключение и GUID. Организация относится к компании своего подключения, своей колонки компании нет; привязка — флаг `enabled`, к другой компании привязать нельзя. Исчезновение из снимка сохраняет флаг. Разрешение загружать счета организации — отдельный флаг `export_allowed` (галочка «Загружать» в карточке, `SetOrganizationExportAction` под `FINANCE_WRITE`: блокирует строку подключения `FOR UPDATE`, пишет AuditLog с компанией подключения); новая организация — `false`, рукопожатие флаг не меняет и отдаёт в `organizations[].export_allowed`. Ответ раскрывает имя только компании подключения (`CompanyFacade::findById`, компания в удалении — без имени). [Контракт обмена](docs/integrations/onec/api-contract.md).

Приём части пакета (`POST /api/onec/v1/bank-statements` или `POST /api/onec/v1/customer-invoices` определяют вид по пути, совместимый `POST /api/onec/v1/packages` требует kind, `ReceivePackageAction`): токен проверяется до разбора тела, `kind` — `invoices` или `bank_statements`, `snapshot_at` обязателен (не позже сервера больше чем на сутки) и входит в сверяемую между частями оболочку, хранится в `onec_package.snapshot_at` (timestamptz, NULL у частей до него), `organization_guids` обязателен (непустой, без повторов, до 1000; хранится отсортированным в `onec_package.organization_guids`, NULL у частей до него), входит в оболочку, и у каждой организации подключения должен быть `export_allowed` (иначе 422; проверка до записи объекта и повторно под блокировкой подключения), база должна совпадать с закреплённой, статус `connected` (`error` → 422, `pending` → 409). Уже принятая часть отвечает без записи в хранилище: тот же SHA-256 исходных байтов → `duplicate:true`, другой → 409. Новая часть: тело через `ObjectStorageInterface` в `onec/{connection}/{kind}/{yyyy}/{mm}/{package_id}/{part}-{sha256}.json.gz` (месяц — `snapshot_at` в UTC; части, принятые до 27.11.2026, лежат по `onec/{connection}/{package_id}/…`, путь читается из строки) вне транзакции, затем в транзакции строка подключения `FOR NO KEY UPDATE` с повторной проверкой токена, статуса и базы, сверка оболочки с другими частями выгрузки, `INSERT … ON CONFLICT DO NOTHING` в `onec_package` (unique `connection_id, package_id, part`) и `last_success_at`. Части одного подключения сериализуются; `FOR SHARE` здесь давал взаимную блокировку с `UPDATE last_success_at`. Порядок: подключение → строка пакета. Перевыпуск токена и отключение (`ReissueTokenAction`, `DisableConnectionAction`) блокируют строку подключения `FOR UPDATE`, отключение заменяет хэш случайным, перевыпуск отключённого ставит `pending`. Чтения кабинета — `OneCConnectionRepository` (`listForCompany`, `getForCompany`, `lockForCompany`, `findRawPart`), всегда с компанией; контроллеры берут активную компанию до обращения к данным, чужое подключение → 404. Доступ — модуль `finance` (`ModuleAccessMap`: префикс `App\OneC\Controller\`): чтение — `FINANCE_READ`, создание, перевыпуск, отключение и «Загружать» — `FINANCE_WRITE`. Сырьё любой компании — только `Admin\DownloadPackagePartController` под `ROLE_ADMIN` через `findRawPartAnyCompany()` (`@companyScopeExempt`).

`OneCBankAccount` принадлежит организации подключения. Поле `bank_accounts` обновляет полный список, отсутствие поля сохраняет список. Исчезновение счёта сохраняет привязку. Для привязки `SetBankAccountLinkAction` проверяет компанию, активность, валюту и отсутствие банка под блокировкой `CashFacade::lockAvailableStatementTarget()`. BankSync после блокировки той же строки проверяет `OneCFacade::hasStatementLink()`. Частичный unique запрещает две привязки 1С к одному денежному счёту.

Полный пакет счетов или выписок запускает `ImportPackage` на `async_pipeline`. После проверки SHA-256 и разрешений загрузка создаёт операции по дням через CashFacade с источником onec. `lockStatementImportUntilCommit()` удерживает ключ импорта до commit пакета. В первой части хранятся результат и сверка. Если к обработке подключение не `connected`, пишется `connection_unavailable` и снимается `queued_at`: повтор части теми же байтами после восстановления ставит пакет в очередь. Команда `app:onec:reprocess <company> <connection> <package>` ставит полный пакет в очередь повторно.

Рукопожатие отдаёт `settings.open_outside_period_months` (`HandshakeAction::OPEN_OUTSIDE_PERIOD_MONTHS`). JSON Schema контракта — `src/OneC/Contract/v1/schema.json` с примерами; счета проверяются по ней при разборе, проверка оболочки — `HandshakeSnapshot` и `PackageEnvelope`. `ContractV1Test` проверяет, что примеры проходят схему и разбор сервера.

## Модуль ServiceGateway

### ServiceGateway: витрина покрытия сервисов

Правило — `docs/architecture/service-gateway.md` (§2.6: экран читает витрину, не сервис).

- Источник — `GET /internal/coverage` сервиса по контракту
  `services/_contracts/service-coverage/v1`. Клиент `ServiceCoverageHttpClient`
  — экземпляр на сервис в `config/services.yaml` (тег `app.service_coverage_client`):
  `ozon-fetcher` — `OZON_FETCHER_BASE_URL` / `OZON_FETCHER_API_TOKEN`, `wb-fetcher` —
  `WB_FETCHER_BASE_URL` / `WB_FETCHER_API_TOKEN`; токен направления «Symfony →
  сервис» (не `INTERNAL_AUTH_TOKEN`), `timeout` 2 с, `max_duration` 5 с,
  `X-Trace-Id`, `$.service` ответа = имя сервиса. Повторов внутри вызова нет —
  повтор делает cron. Пустые адрес или токен — обновление сервиса выключено.
  Вкладки страницы — реестр `CoverageServices` (имя → вкладка, env токена).
- Разбор `ServiceCoverageV1Parser` строгий: лишний или недостающий ключ, тип,
  формат (`period_key` — `YYYY-MM-DD`, `YYYY-MM`, ISO-неделя `YYYY-Www` или
  `ref`), дубль строки → `ContractViolationException`. Транспорт, таймаут,
  ответ не 200 → `ServiceUnavailableException`.
- Витрина: `service_coverage_snapshot` (одна строка на сервис: `generated_at`,
  `refreshed_at`, окно, `cabinets_total`) и `service_coverage_row`
  (`service × resource_type × period_key` → `cabinets_expected` и шесть
  счётчиков статусов, `last_success_at`; уникальный ключ по трём полям).
  Данных компаний нет — методы Repository помечены `@companyScopeExempt`.
- `RefreshServiceCoverageAction` вызывает сервис до транзакции и заменяет
  снимок сервиса одной транзакцией (`wrapInTransaction`): сбой вызова или
  контракта оставляет витрину прежней.
- `app:service-gateway:coverage:refresh` обходит все клиенты, lock на сервис;
  сбой одного сервиса не мешает остальным. На сервис: выключено → INFO;
  недоступен → WARNING и exit 0 (ненулевой exit без `error` — ошибка в GlitchTip, `ConsoleExitCodeReporter`);
  нарушение контракта → ERROR, итог команды — exit 1, остальные сервисы обновлены.
- Страница «Покрытие Сервис GO» — `ServiceCoverageController`,
  `admin_service_gateway_coverage` → `GET /admin/services/coverage?service=ozon-fetcher|wb-fetcher&month=YYYY-MM`,
  вкладки Ozon | Wildberries (месяц сохраняется), без `service` — Ozon, неизвестный → 404;
  `ROLE_ADMIN`, exempt в `ModuleAccessMap`. Месяцы — только M, M-1, M-2 (МСК), иначе redirect с flash
  на тот же сервис. Прежний адрес `/admin/services/ozon-fetcher/coverage`
  (`admin_service_gateway_ozon_fetcher_coverage`, `LegacyOzonFetcherCoverageController`) — 301 на вкладку Ozon.
  Сетку строит `CoverageHeatmapBuilder` (без БД), обязательные строки — по сервису: дневные отчёты —
  ячейка на день; недельные (`YYYY-Www`) — ячейка на ISO-неделю шириной в её дни внутри месяца
  (`IsoWeeks`), «будущая», пока неделя не закончилась; месячные и справочник — одна ячейка на месяц;
  цвета `ok`/`partial`/`err`/`empty`/`future` (`kit/components/coverage.css`); «устарело» — снимок старше 30 минут.
- Чтение — `ServiceCoverageMonthQuery::fetch($service, 'YYYY-MM')`: снимок и
  строки месяца (дни месяца, ключ месяца, ISO-недели, пересекающие месяц, `ref`) одним запросом —
  согласованный снимок при параллельной замене.

### ServiceGateway: ai-service

ТЗ — `docs/tasks/ai/TZ_AI_service_VashFinDir.md`; сервис — `services/ai-service`
(Python, постоянные API и business worker); контракт — `services/_contracts/ai-task/v1`.

- Доступ — `AiServiceAccess`: `AI_SERVICE_BASE_URL`,
  `AI_SERVICE_API_TOKEN` (направление «Symfony → сервис») — настройка подключения; любое
  пустое значение — выключено для всех. Компания получает ИИ, только если подключена
  администратором: строка в `ai_company_access` (unique `company_id`), переключатель «ИИ» у
  кабинета в `/admin/users` → `POST /admin/ai/companies/{companyId}/access` →
  `SetAiCompanyAccessAction` (одна инструкция SQL, повтор безопасен; коммитит сама).
- `AiTaskFacadeInterface`: `isEnabledForCompany`, `enabledCompanyIds(list)` (сервис включён и
  компания подключена, одним запросом), `connectedCompanyIds()` (охват cron
  `ai-categorize --all-enabled` — все подключённые, в т. ч. без новых операций),
  `isServiceEnabled`, `grantedCompanyIds(list)` (подключение без учёта выключателя — админка),
  `budgetFor`, `companyOverview`, `exhaustedCompanyIds(list)`, `adminAccessForCompanies(list)` (состояния подключённых кабинетов и их
  исчерпанные лимиты одним SQL-запросом),
  `recordRun` (журнал; одна инструкция
  SQL, коммитится сама).
- Учёт расходов — `ai_usage`: строка на принятый результат (токены, модель, `cost_rub` по
  `ai.prices` в `config/packages/ai_prices.yaml` — копия `services/ai-service/config/prices.yaml`,
  сверка — pytest сервиса). Пишет `ImportAiResultsAction` в транзакции потребителя,
  `ON CONFLICT (task_id) DO NOTHING`.
- Лимиты — `ai_company_access.monthly_limit_rub` (по умолчанию 500 ₽) и `lookback_days` (7/30/90),
  общий `ai.monthly_limit_rub` (5000 ₽); месяц — календарный МСК. `RequestCashAiCategorizationAction`
  проверяет лимит перед запуском компании (`budget_exceeded`, перерасход — не больше одного запуска)
  и не шлёт новые пачки, пока есть запросы без ответа (`awaiting_results`); стоимость — по
  наибольшей цене среди моделей результата (токены в контракте — суммой);
  переотправка задач без ответа лимитом не останавливается. Правка — `UpdateAiCompanyLimitsAction`.
- Журнал запусков — `ai_run` (компания, итог, причина пропуска, класс исключения; 90 дней).
  Гейт `app:ai-service:health-check` (cron :50): компания без запуска > 3 ч или ≥ 50 % `failed`
  при ≥ 10 результатах за сутки — `error`; исчерпанный лимит — `warning`.
- Админка: `/admin/ai/companies/{companyId}` (`Admin\AiCompanyPageController` — в Admin, чтобы не
  дать цикл Cash ↔ ServiceGateway) — подключение, расход, запуски, подсказки за 7 дней
  (`CashFacade::getAiSuggestionStats`), форма лимитов → `POST …/limits`.
- Провайдеры моделей (OpenAI, DeepSeek, Kimi) — только через шлюз
  `ai.vashfindir.ru` (`docs/tasks/ai/gateway/`): в `services/ai-service/config/routes.yaml`
  `base_url` шлюза и один токен `AI_GATEWAY_TOKEN`, ключи провайдеров — только на
  шлюзе. При заданном `AI_SERVICE_LLM_GATEWAY_URL` (прод-compose) провайдер мимо
  шлюза не загружается — сервис не стартует. Связь: `gateway-check` (бесплатно,
  в деплое при включённом сервисе), `llm-ping`.
- `AiTaskFacadeInterface` (реализация `AiTaskFacade`):
  `requestTask(companyId, taskType, payload, idempotencyKey, ?requestedByUserId): ?string` —
  выводит `task_id` из компании, типа и ключа (UUIDv5: повтор — тот же `task_id`)
  и диспатчит `SubmitAiTaskMessage`; null —
  выключено для компании. Ничего не пишет и не коммитит; вызывать после commit
  своей транзакции. `taskIdFor(companyId, taskType, idempotencyKey): string` —
  тот же `task_id` без постановки: потребитель записывает его в своей транзакции
  до `requestTask`. `isEnabledForCompany(companyId): bool`.
- `AiTaskFacadeInterface::PLATFORM_COMPANY_ID` — компания платформы для задач по общим данным
  (справочник кодов маркетплейсов): включена вместе с сервисом, без строки в `ai_company_access`;
  расход в `ai_usage` под этим id входит только в общий лимит, бюджет клиентов не трогает.
- `SubmitAiTaskMessage` → `async_sync`. `SubmitAiTaskHandler` — `POST /internal/tasks`
  с `Idempotency-Key`: сервис недоступен → исключение без Recoverable-маркера
  (повторы по `max_retries` транспорта, затем `failed`; Recoverable обходит
  лимит), выключено для компании → сообщение снимается с WARNING, отказ
  сервиса (`AiTaskRejectedException`, стабильный `code`) или нарушение
  контракта → `Unrecoverable`.
- Клиент `AiServiceClient`: `timeout` 3 с, `max_duration` 10 с, `X-Trace-Id`;
  транспорт, 401, 408, 429, 5xx → `ServiceUnavailableException`; прочие коды →
  `AiTaskRejectedException`. Разбор `AiTaskV1Parser` строгий, как у
  `ServiceCoverageV1Parser`, но результат с нарушением откладывается
  (`AiResultsPage::$invalid`), а не отвергает страницу; фикстуры парсера —
  копии `examples` контракта (тест сервиса сверяет их побайтно).
- Результаты: `ImportAiResultsAction` — pull `GET /internal/tasks?status=done`
  страницами по 100 до конца очереди (курсор обязан расти); HTTP вне
  транзакции → каждый результат в своей `wrapInTransaction` → `ack` страницы
  после commit. Сбой ack — сервис отдаст результаты снова, потребители
  идемпотентны по `taskId`. Без потребителя, сбой потребителя (EM
  пересоздаётся через `ManagerRegistry::resetManager()`), нарушение контракта —
  результат не подтверждается и остаётся в сервисе, не загораживая следующие;
  по каждому виду — один агрегированный ERROR за прогон.
- Потребитель — `AiTaskResultConsumerInterface` (тег
  `app.service_gateway.ai_task_result_consumer`): `supports(taskType)`,
  `consume(AiTaskResult)`; только `persist()`, транзакцией владеет импорт. Потребителей одного task_type
  может быть несколько (`marketplace_source_type_draft` — переводчики Ozon и WB): вызываются все в одной
  транзакции, каждый игнорирует чужие задачи; расход записывается один раз.
  Вход `AiTaskResult` — DTO (`status` — `AiResultStatus`: `accepted`,
  `needs_review`, `rejected`, `failed`; `checks` — `list<AiCheck>`; `output` —
  массив по контракту задачи). Сейчас — `EchoAiTaskResultConsumer` (только лог)
  и `Cash\Application\Service\CashCategorizationResultConsumer`
  (`categorize_transactions`, см. «Cash: ИИ-подсказки статей ДДС»).
- Команды: `app:ai-service:echo --company-id=` — диагностическая задача
  `echo`; `app:ai-service:import-results` (lock) — один проход импорта.
  Cron импорта не подключён (вывод в прод — отдельное одобрение).

### ServiceGateway: канал фактов

Контракт — `services/_contracts/source-fact-envelope/v1` (pull + ack). Клиент —
`SourceFactsHttpClient`, по экземпляру на сервис с тегом `app.source_facts_client`
(`services.yaml`): ozon-fetcher (`OZON_FETCHER_BASE_URL`/`_API_TOKEN`), wb-fetcher
(`WB_FETCHER_BASE_URL`/`_API_TOKEN`). Клиент без базового URL в `sources()` не попадает.

- `SourceFactsGatewayFacadeInterface`: `sources()` (сервис → публикуемые ресурсы:
  `ozon.finance.accrual-by-day`, `ozon.finance.accrual-types`, `ozon.ads.statistics`, `ozon.ads.statistics.orders`, `ozon.ads.expense`, `ozon.ads.campaigns`, `ozon.analytics.funnel`, `ozon.orders.fbo`, `ozon.orders.fbs`, `wb.finance.sales-report.daily`,
  `wb.ads.daily`, `wb.analytics.funnel`), `batches()`, `page()`, `ack()`. Данных не меняет и не коммитит.
- Для уже полученных пачек `MarketplaceFacade::sellerCompaniesForBatches` сопоставляет connection_ref с кабинетом по активным и приостановленным модулем Seller-подключениям Ozon и WB. Если подключения нет, companyId = null.
- Страница отдаётся телом ответа как есть (`SourceFactPage::body`), проверенным по контракту:
  числа источника не проходят через `float` PHP. 404 и 502 страницы — `ContractViolationException`
  (повтор бесполезен), остальные не-200 и транспорт — `ServiceUnavailableException`.

## Модуль Settlement
- SettlementFacade::correctDealDebt меняет остаток долга. dealPayable проводит обязательство перед покупателем. refundDeal регистрирует выплату из ДДС и гасит обязательство либо уменьшает аванс полученный. В последнем случае ALLOCATION содержит advanceRefund=true, при повторном построении используются ADVANCE_RECEIVED и UNALLOCATED_OUT. Одна пара оплаты и акта может иметь несколько зачётов по датам увеличения стоимости.

### Settlement: ядро взаиморасчётов

Явное распределение в сделках списывает только UNALLOCATED_IN. Выбранный аванс переводится из UNALLOCATED_IN в ADVANCE_RECEIVED по сумме назначения. Несколько сделок используют одну позицию платежа. Отмена распределения возвращает её в нераспределённые поступления.

При отмене акта из смешанной оплаты в нераспределённые поступления переводится только освобождённая оплата долга. Остаток аванса доступен для следующих актов. При наличии обеих сумм автоматический зачёт в Deals использует только аванс.

`Settlement` хранит независимые основания расчётов по контрагентам. Проводимые
ручные документы: OPENING/OBLIGATION; корректировка и отмена — отдельные записи.
`SettlementDocument`, `SettlementItem`, `SettlementMovement`, `SettlementBook`,
`SettlementAllocation`, `SettlementSourceLink` принадлежат компании через `string companyId`.
Распределения связывают долговые и платёжные позиции M:N; source links защищают
активные связи с ДДС/ОПиУ. Расчётные документы доступны в `/settlements/documents`.

Все денежные поля — существующий `App\Shared\Domain\ValueObject\Money`,
ORM Embeddable/MoneyAmountType; signed Money у движения, положительная сумма
у документа/позиции. Остатки не редактируются отдельно.

Actions ConfigureSettlementBook/CreateSettlementDocument/PostSettlementDocument/
CorrectSettlementItem/ReverseSettlementDocument владеют `wrapInTransaction`.
SettlementRepository и SettlementRegisterUpdater не вызывают flush/commit.
Порядок блокировок: Company financialAccess(..., lock: true) FOR SHARE →
SettlementBook FOR UPDATE → позиции по отсортированным ID; для первоначального
создания книги — advisory lock settlement:companyId после company lock.
Проведённые документы неизменяемы; повтор по requestId возвращает исходный результат,
повтор отмены исходного документа с новым requestId возвращает существующую отмену.
Коррекции/отмены проверяют неотрицательность всей последующей истории позиции.
Порядок событий: effectiveDate, eventSequence; номер выдаётся из SettlementBook
под FOR UPDATE, уникален по компании и сохраняется в SettlementDocument. UUID
не используется для определения порядка разных финансовых событий.

`CompanyFacade::getFinanceLockBefore(string $companyId): ?DateTimeImmutable`
читает текущую границу через DBAL CompanyRepository, обходя кэш сущности Company;
потребитель вызывает его под блокировкой company в транзакции мутации.

#### Settlement source contracts

`CashFacade::getSettlementSourceForUpdate(string $companyId, string $transactionId): CashSettlementSource`
requires an active caller transaction; company-scoped DBAL projection locks current Cash row and returns
id/company/counterparty, Money amount, date, CashDirection, deleted/transfer flags, fingerprint.
`FinanceFacade::getSettlementSourceForUpdate(string $companyId, string $documentId): FinanceSettlementSource`
locks linked Cash before Finance header and returns header status/type/source, counterparty/date,
sorted operation IDs/fingerprint and optional linked Cash ID. No P&L float total is read.
Both methods perform no flush/commit; transaction belongs to the Settlement Action.

RegisterCashSettlementAction includes payment once via active source link and preserves original
Cash allocatedAmount. CreateSettlementFromFinanceAction creates a draft with explicitly supplied Money;
PostSettlementDocumentAction rereads source/fingerprint before activating link and creating debt.
Материальные изменения источников блокируются source-owned событиями
CashSettlementSourceChanging / FinanceSettlementSourceChanging и подписчиком
SettlementSourceMutationSubscriber. Источник блокируется до события; active source
link исключает изменение суммы/даты/валюты/контрагента/направления/операций и удаление.
Описание/комментарии разрешены. Все write paths и доказательства —
docs/tasks/counterparty-settlements/source-write-paths.md.

FinanceSettlementSourceQuery хранит единый canonical fingerprint для сохранённой
и изменённой формы; header-only lock используется для удаления/restore без загрузки
больших marketplace операций. Чужие source Entity не возвращаются через новый контракт.
Физическое удаление пересчитывает день из перечитанного под блокировкой документа.

ImportBank1CStatementAction владеет whole-file transaction и CashImportAccountLock:
company FOR SHARE → session account lease → real overwrite target Cash IDs ASC; lease
остаётся до внешнего commit/rollback. Сервис получает server-owned ownership flag,
не освобождает чужую lease и отклоняет неподдерживаемого transactional caller.
Новые существующие overwrite targets вне prelocked set отклоняются. После rollback
журнал завершается отдельным scoped DBAL update, деньги пакета не сохраняются.

SettlementSourceExceptionListener отображает SourceInUseException в HTTP422:
JSON error.code=settlement_source_in_use для API/Accept JSON. SourceInUseException
наследует DomainException: существующие HTML source controllers сохраняют форму
или flash+redirect. Подтверждение импорта 1С ловит business DomainException и
возвращает к сохранённому предпросмотру.

#### Settlement: погашения, отчёты и восстановление

`SettlementFacadeInterface::report(companyId, SettlementReportFilter)` и `card(companyId,
counterpartyId, filter)` возвращают readonly DTO с Money. Один SQL-снимок содержит
страницу, полные totals и карточку; подписи включая архивные — пакетным
`CounterpartyFacade::getLabelsByIds(companyId, ids)`. Период не раньше cutoff.

`AllocateSettlementAction` принимает фактические доступные Money двух позиций,
сериализует книгу и проверяет все последующие остатки отдельно по корзинам.
ALLOCATION имеет собственную event identity; CLASSIFICATION переносит лишь
свободный остаток; отмены добавляют датированное обратное событие.

`app:settlement:verify <companyId>` независимо воспроизводит первичные факты;
`app:settlement:rebuild <companyId>` — dry-run, запись только `--execute`.
Maintenance Action: CompanyFacade::lockFinancialMaintenance (exclusive company),
затем Cash в сортировке ID (включая ссылки Finance), Finance, книга.
FinanceFacade::getSettlementSourceCashIds подготавливает общий порядок;
optional prelockedCashIds не допускает позднее получение нового Cash вне порядка.
Проверка и восстановление блокируют и сверяют активные источники: fingerprint,
фактические Money/контрагента/направление/дату Cash и допустимость Finance.
Полная сумма основания Finance остаётся независимой от суммы ОПиУ.
Изменившийся fingerprint активного источника запрещает rebuild. Первичные
документы, позиции и распределения не переписываются; восстанавливаются только
движения и source links с активным документом и датой последней отмены.
Производственный execute требует отдельного именованного одобрения владельца.

`SettlementPostingPolicy::assertBaseDocument` задаёт общие сочетания вида,
корзины и источника для создания, проведения и независимого воспроизведения.
OPENING: ручной источник и четыре начальные корзины строго на cutoff;
OBLIGATION: receivable/payable, ручной либо явный Finance;
PAYMENT: только Cash и четыре платёжные корзины.
`paymentBucket` использует фактическое направление Cash и явное подтверждение аванса.
Воспроизведение проверяет даты/порядок событий, snapshot источника и согласованность
позиций; ошибочные первичные факты отклоняет без изменения регистра.
`SettlementMutationPolicy` использует существующий ClockInterface и московскую
дату. Новая запись требует открытого периода; историческое воспроизведение
допускает уже закрытый период, сохраняя cutoff и запрет будущих фактов.

#### Settlement HTTP/UI

HTML раздел `/settlements`: сводка, карточка `/counterparties/{id}`, отдельные
`/documents` и `/documents/{id}`. FINANCE_READ/WRITE через ModuleAccessMap и
IsGranted (GET — READ, POST — inline WRITE до данных); company из ActiveCompanyService до данных; mutation Actions повторяют
fresh authorization под блокировками. Setup CSRF intention включает companyId.
Формы имеют requestId, проведение version/CSRF, суммы — SettlementAmountType
(RUB, явная проверка2знаков до Money parser). Пустые обязательные значения
отклоняются server constraints, false допустим для bool choices.

PreviewSettlementSourceAction открывает короткую транзакцию для существующих
locked Cash/Finance Facades и свежую проверку FINANCE_READ; не проводит ничего. Реальные mutations отдельными
Actions снова проверяют источники. GET+POST страниц отмены/классификации только
собирают explicit date/reason; ledger изменяется лишь Actions.

SettlementUiQuery возвращает scoped own entities/readonly position DTO и QB
документов под Pagerfanta; labels/reversals batch. Карточка ограничена страницей
движений, формы имеют подписанный preview50позиций и полный scoped choice set.
Doc detail показывает текущий свободный остаток и связь обеих сторон погашения.
Все money HTML значения — точные строки через vf_money/vf_amount.

## Модуль Telegram

### Telegram: фасад для других модулей

`App\Telegram\Facade\TelegramFacadeInterface` (реализация `TelegramFacade`):

- `sendDocumentToCompany(companyId, path, fileName, caption): array{sent, failed}` — файл (multipart
  `sendDocument`, подпись ≤ 1024 символов) каждому пользователю с активной привязкой
  `client_bindings` к компании у активного бота. Нет бота или привязок — `0/0`. HTTP вызывается вне
  транзакций, данных не пишет; сбой одного получателя — `warning` и `failed`, остальным отправляется.
  Потребитель — недельный отчёт `MarketplaceEconomics`.

### Telegram → Cash: контракт интеграции

#### Сообщение бота → ДДС

ИИ в боте нет: текст операции разбирает `CreateTelegramCashTransactionAction`
регулярками (сумма — первое число, направление — знак или слово) и сразу пишет
в ДДС выбранной кассы (цепочка ниже). Кнопки `pi:` старых карточек отвечают
«разбор отключён» и ничего не меняют; правка сообщения (`edited_message`)
игнорируется. Право записи и выбор кассы — `TelegramBindingAction`.

#### Черновики Cash (MCP)

`cash_payment_intake_draft` хранит черновики платежей MCP: создание —
`CashFacade::createMcpCashDraft`, чтение/подтверждение/отмена —
`PaymentIntakeAction` (`listMcpDrafts`, `getMcpDraft`, `confirmMcp`, `cancelMcp`);
другие источники черновиков недоступны. Подтверждение в одной транзакции пишет
ДДС (`import_source=mcp`, `external_id = draftId/itemId`) и ставит
`cash_event_pending`; `CashTransactionsChanged` отправляется после commit. Если
отправка упала, cron `app:cash:recover-payment-intake` переотправляет событие
по всем компаниям (порции по 100, платежи не меняет); сбой компании — ERROR,
остальные идут дальше, exit 1.

#### Legacy: одна операция из сообщения

Telegram создаёт ДДС-транзакции только через цепочку:

`TelegramWebhookController` → `CreateTelegramCashTransactionAction` → `CashFacade::createTransaction()`.

**Telegram externalId:**
- `telegram:{sha256(botId|chatId|messageId)}`
- Технически: `externalId = 'telegram:' . hash('sha256', botId . '|' . chatId . '|' . messageId)`

**Telegram rawData:**
- `source = telegram`
- `update_id`
- `message_id`
- `chat_id`
- `from_id`
- `message_date`
- `text`
- `bot_id_fallback`

Если `chatId`/`messageId` отсутствуют:
- `CashTransaction` не создаётся;
- webhook отвечает `ok`;
- пишется warning.

**Webhook URL (конфигурация):**
- Публичный URL вебхука задаётся через `.env` → `TELEGRAM_WEBHOOK_URL` (параметр `telegram.webhook_url`, bind `string $telegramWebhookUrl`).
- Используется в `TelegramBotController::webhookSet()` (вызов `setWebhook`) и проверке статуса.
- Прод-дефолт — шлюз `gateway/` (сайт `tg.vashfindir.ru`): `https://tg.vashfindir.ru/telegram/webhook`. Хардкод URL запрещён.
- В проде значение передаётся через `docker-compose.prod.yml` (якорь `x-php-env`), а не через репозиторный `.env`.

**Webhook secret_token (аутентификация):**
- `TELEGRAM_WEBHOOK_SECRET` (параметр `telegram.webhook_secret`, bind `string $telegramWebhookSecret`).
- При `setWebhook` передаётся как `secret_token`; Telegram шлёт его в заголовке `X-Telegram-Bot-Api-Secret-Token`.
- `TelegramWebhookController` сверяет заголовок (`hash_equals`); несовпадение → HTTP 403, апдейт не обрабатывается.
- Пустой секрет = проверка выключена (для совместимости при rollout). В проде задать случайным значением и переустановить вебхук.

**Telegram Bot API base URL (исходящие вызовы):**
- `TELEGRAM_API_BASE_URL` (параметр `telegram.api_base_url`, bind `string $telegramApiBaseUrl`), без завершающего слэша.
- Используется во ВСЕХ исходящих вызовах: `sendMessage`/`editMessageText`/`getFile`/скачивание файла (`TelegramWebhookController`) и `setWebhook`/`getWebhookInfo` (`TelegramBotController`).
- Дефолт `https://api.telegram.org`. В проде app-сервер не имеет прямого доступа к Telegram → значение `https://tg.vashfindir.ru/bot-api` (reverse-proxy на шлюзе `gateway/`, `location /bot-api/`, доступ по IP app-сервера).
- Схема: вход — `tg.vashfindir.ru/telegram/webhook` → app; выход — app → `tg.vashfindir.ru/bot-api/` → `api.telegram.org`.
- Шлюз — проект `gateway/` (`gateway/README.md`): системный nginx на хосте `109.73.204.179` (там же `mybots.vashfindir.ru`, его не трогать), сайт `gateway/nginx/sites/tg.vashfindir.ru.conf` (на хосте `sites-available/tg-gateway`), общие сниппеты `app-only.conf` (IP app — `conf.d/gateway-app.conf`, `geo` + `return 403`) и `upstream-tls.conf`, JSON access log `gateway_json`; сайт `ai.vashfindir.ru` — прокси к OpenAI/DeepSeek/Kimi для ai-service (только IP app + токен шлюза `AI_GATEWAY_TOKEN`, ключи провайдеров только на шлюзе в `/etc/nginx/gateway-secrets.conf`, `docs/tasks/ai/gateway/g1.md`); сертификат certbot (`certbot certonly --nginx`). Деплой — `.github/workflows/deploy-gateway.yml`: на PR `nginx -t` в контейнере, на master установка всего набора с бэкапом, `nginx -t`, reload и проверками, при провале — откат набора целиком; секреты `TG_SSH_PRIVATE_KEY`, `TG_SERVER_HOST`, `TG_SERVER_USER`. `/bot-api/` — только IP app, без access log (токен бота в URL).

**Политика обработки ошибок вебхука:**
- `TelegramWebhookController` ВСЕГДА отвечает HTTP 200 (иначе Telegram ретраит апдейт).
- Ошибки не глушатся: непойманные исключения и сбои создания ДДС логируются через `LoggerInterface::error` (→ Sentry).
- Доменные ошибки создания операции (`\DomainException`, напр. закрытый период; `CurrencyMismatchException`) показываются пользователю текстом в чат; прочие сбои → сообщение «Не удалось сохранить операцию, попробуйте позже».
- Нулевая сумма (`0.00`) операцией не считается — пользователю возвращается подсказка формата.
- **Ни одна ветка не завершается молча.** Дубль по `external_id` и неполная идентичность
  сообщения тоже отвечают пользователю в чат: 200 без ответа неотличим снаружи от
  мёртвого бота, и именно так выглядел инцидент 13.09.2026.
- Логи вебхука идут в **отдельный канал Monolog `telegram`** (не в общий `app`). На проде
  у канала свой stream-handler уровня `info`, потому что `main` — `fingers_crossed` с
  `action_level: error`, и INFO из него до stderr не доходит. `ERROR` канала по-прежнему
  попадает в Sentry/GlitchTip: sentry-хендлер не ограничен списком каналов
  (инвариант `SentryChannelCoverageTest`).
- Уровни сбоев Bot API: `403`/`429` — `WARNING` (проходят сами: бот заблокирован, flood
  control); всё остальное, включая `400`, `401`, `5xx`, ответ без `ok:true` и ответ не от
  Telegram (шлюз `gateway/`, прокси) — `ERROR`, потому что ответа не получит уже никто.
- В логи канала не попадают: текст сообщения пользователя (суммы, контрагенты, назначения
  платежей), токен привязки из `/start` и токен бота — он лежит в URL Bot API и вырезается
  из текста исключений перед логированием.

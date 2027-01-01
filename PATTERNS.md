# PATTERNS.md — VashFinDir

> Читай нужный раздел по задаче, не весь файл.
> Новые разделы — только в конец файла; номера существующих разделов не менять (CLAUDE.md ссылается на них по номерам).
> Примеры на Product/Deal/Order и т.п. — иллюстративные, не из кодовой базы. Реальные эталоны помечены строкой «Эталон: ..., проверено <дата>» и подтверждены grep по коду.
> История правок — `git log PATTERNS.md`. Дата «проверено» у эталона — день, когда его сверяли с кодом.

## Навигация

- [1. Слои и ответственность](#1-слои-и-ответственность) — куда положить код, любая новая задача
- [2. Controller](#2-controller) — новый endpoint, HTTP-вход/выход
- [3. Action](#3-action) — оркестрация, транзакция, flush
- [4. Domain: Policy и Value Object](#4-domain-policy-и-value-object) — бизнес-правило, инвариант
- [5. Infrastructure: Contracts](#5-infrastructure-contracts) — внешний API, адаптер
- [6. Infrastructure: Query](#6-infrastructure-query) — чтение из БД, списки, пагинация
- [7. Facade](#7-facade) — вызов чужого модуля, новый публичный метод
- [8. Формы с данными чужого модуля](#8-формы-с-данными-чужого-модуля) — форма со справочником другого модуля
- [9. Tagged Services](#9-tagged-services) — коллекция обработчиков, плагинная точка
- [10. Messenger: Message и Handler](#10-messenger-message-и-handler) — async-задача, новый Message
- [11. Entity](#11-entity) — новая сущность, поля, UUID, companyId
- [12. DTO](#12-dto) — перенос данных между слоями
- [13. Обработка ошибок](#13-обработка-ошибок) — исключения, HTTP-статусы, error-формат
- [14. Multi-tenancy: изоляция данных](#14-multi-tenancy-изоляция-данных) — любой Repository-запрос, Controller с данными
- [15. Doctrine Listeners](#15-doctrine-listeners) — автодействие при сохранении Entity
- [16. Тесты](#16-тесты) — новый тест, структура, данные
- [17. Entity Builder](#17-entity-builder) — тестовые данные для Entity
- [18. Decision Matrix](#18-decision-matrix) — выбор слоя для логики
- [19. OpenAPI / Nelmio](#19-openapi--nelmio) — публичный API, документация endpoint
- [20. Событийная модель: Доменные события](#20-событийная-модель-доменные-события) — реакция на смену состояния
- [21. Оптимистичная блокировка](#21-оптимистичная-блокировка) — конкурентное редактирование
- [22. Idempotency: повтор запроса, сообщения и эффекта](#22-idempotency-повтор-запроса-сообщения-и-эффекта) — ключ повтора, retry, отметка вместо dispatch
- [23. Логирование: выбор уровня (error vs warning)](#23-логирование-выбор-уровня-error-vs-warning) — уровень лога, GlitchTip-алерты
- [24. Финансовые типы данных](#24-финансовые-типы-данных) — деньги, проценты, округление
- [25. Request / Response DTO](#25-request--response-dto) — API-контракты

---

## 1. Слои и ответственность

| Слой | Отвечает за | НЕ отвечает за |
|---|---|---|
| **Controller** | HTTP: десериализация → Action → Response | Бизнес-логика, SQL, валидация |
| **Action** | Оркестрация: Entity, Domain-политики, flush | HTTP, Session, шаблоны |
| **Domain** | Бизнес-правила, инварианты, Value Objects | Doctrine, HTTP, внешние API |
| **Infrastructure** | БД-запросы, HTTP-клиенты, внешние системы | Бизнес-решения |
| **Facade** | Публичный API модуля для других модулей | Собственная бизнес-логика |

Эталонный поток:
```
Controller → Action → Domain Policy → Infrastructure (Checker/Query)
```

---

## 2. Controller

> Примеры в разделе иллюстративные, не из кодовой базы.

```php
// src/Catalog/Controller/Api/ProductCreateController.php
#[OA\Tag(name: 'Catalog')]
final class ProductCreateController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CreateProductAction $action,
    ) {}

    #[Route('/api/products', methods: ['POST'])]
    public function __invoke(#[MapRequestPayload] CreateProductRequest $request): JsonResponse
    {
        $companyId = $this->companyService->getActiveCompany()->getId();

        $id = ($this->action)($companyId, CreateProductCommand::fromRequest($request));

        return $this->json(['data' => ['id' => $id]], 201);
    }
}
```

**Правила:** один контроллер = один `__invoke` · маршруты через `#[Route]` · ноль бизнес-логики · доменные исключения в JSON-контроллере не ловить — их переводит ExceptionListener модуля (§13)

---

## 3. Action

```php
// src/Catalog/Application/CreateProductAction.php
final class CreateProductAction
{
    public function __construct(
        private readonly ProductSkuPolicy $skuPolicy,
        private readonly CompanyFacade $companyFacade,
        private readonly EntityManagerInterface $em,
    ) {}

    public function __invoke(string $companyId, CreateProductCommand $cmd): string
    {
        $company = $this->companyFacade->findById($companyId)
            ?? throw new \DomainException('Компания не найдена.');

        $this->skuPolicy->assertSkuIsUnique($cmd->sku, $companyId);

        $product = new Product(Uuid::uuid7()->toString(), $companyId, $cmd->name);
        $product->setSku($cmd->sku);

        $this->em->persist($product);
        $this->em->flush(); // flush — только здесь

        return $product->getId();
    }
}
```

**Правила:** без `Request`/`Response` · Action — граница транзакции: `flush()` / `wrapInTransaction()` здесь (ещё допустимо в MessageHandler и консольной Command), не в сервисе и не в Repository · Action, вызванный из другого Action/Handler/Facade, не коммитит · пакет >100 записей: сервис отдаёт порции, `flush()` + `clear()` каждые N делает Action · максимум ~100 строк · побочные эффекты → Messenger dispatch после commit; обязательный эффект — отметка в той же транзакции

Эталон: `CreateProductAction`, проверено 2026-09-13

### 3.1. Сценарий из нескольких шагов: `wrapInTransaction()` + блокировка

Голый `flush()` выше — один агрегат. Когда сценарий пишет несколько агрегатов,
берёт блокировку или пересчитывает производные, весь сценарий — одна
транзакция. Промежуточный `flush()` внутри неё нормален: следующий шаг читает
записанное из БД.

```php
final class CreateDocumentFromTransactionAction
{
    public function __invoke(string $companyId, string $transactionId, string $requestKey): string
    {
        return $this->em->wrapInTransaction(function () use ($companyId, $transactionId, $requestKey): string {
            // 1. Блокировка источника ДО проверки остатка; refresh — чтобы остаток
            //    считался по свежей коллекции документов, а не по загруженной до ожидания.
            $tx = $this->transactions->getForUpdate($companyId, $transactionId); // SELECT … FOR UPDATE

            // 2. Повтор того же запроса — вернуть исходный результат.
            if (null !== $existing = $this->financeFacade->findDocumentIdByRequestKey($companyId, $requestKey)) {
                return $existing;
            }

            // $amount, $command, $day собираются из $tx, как в текущем Action.
            $tx->assertCanAllocate($amount);
            $documentId = $this->financeFacade->createDocumentFromCashTransaction($companyId, $tx, $command); // только persist

            $this->em->flush();                                           // пересчёт читает документ из БД
            $this->financeFacade->recalcPLRegisterDay($companyId, $day);  // без своего flush, под advisory lock дня

            return $documentId;
        });
        // Исключение внутри — rollback и закрытый EM: повторять сценарий целиком.
    }
}
```

Порядок блокировок: компания → счёт → день, ключи одного уровня —
отсортированными. HTTP к внешним системам — до транзакции или отдельным
сообщением. Журнал, который должен пережить откат, — после rollback отдельной
транзакцией: DBAL через соединение EM откатывается вместе с ним.

Пример — схема, имена методов условные. Эталон:
`App\Cash\Application\Document\CreateDocumentFromTransactionAction`, проверено
2026-12-12. В коде ключа запроса нет: повтор отсекается остатком под
`FOR UPDATE`; чтение под блокировкой — `findOneByIdAndCompanyIdForUpdate()` после
`clear()`, пересчёт регистра — `updatePLRegisterForDocument()`.

---

## 4. Domain: Policy и Value Object

### Policy

```php
final class ProductSkuPolicy
{
    public function __construct(
        private readonly ProductSkuUniquenessChecker $checker,
    ) {}

    public function assertSkuIsUnique(string $sku, string $companyId): void
    {
        if (!$this->checker->isUnique($sku, $companyId)) {
            throw new \DomainException('SKU уже занят в рамках компании.');
        }
    }
}
```

### Value Object

Иллюстрация (класса `ListingKey` в коде нет — живой эталон ниже):

```php
final readonly class ListingKey
{
    public function __construct(
        public readonly string $marketplaceSku,
        public readonly string $size,
    ) {}

    public function toString(): string { return "{$this->marketplaceSku}:{$this->size}"; }

    public static function fromString(string $key): self
    {
        [$sku, $size] = explode(':', $key, 2);
        return new self($sku, $size);
    }
}
```

**Когда выделять:** логика нужна в нескольких Actions · правило сложнее одного `if` · есть понятие из предметной области

Эталон: `ProductSkuPolicy`, `CounterpartyName`, проверено 2026-09-27

---

## 5. Infrastructure: Contracts

Domain объявляет интерфейс — Infrastructure реализует.

```php
// Domain — что нужно
interface ProductSkuUniquenessChecker
{
    public function isUnique(string $sku, string $companyId): bool;
}

// Infrastructure — как
final class ProductSkuUniquenessCheckerDoctrine implements ProductSkuUniquenessChecker
{
    public function __construct(private readonly Connection $connection) {}

    public function isUnique(string $sku, string $companyId): bool
    {
        $count = $this->connection->fetchOne(
            'SELECT COUNT(*) FROM products WHERE sku = :sku AND company_id = :companyId',
            compact('sku', 'companyId'),
        );
        return (int) $count === 0;
    }
}
```

```yaml
# config/services.yaml
App\Catalog\Domain\ProductSkuUniquenessChecker:
    '@App\Catalog\Infrastructure\ProductSkuUniquenessCheckerDoctrine'
```

Для внешних API — та же структура: интерфейс в `Domain/` (`App\BankSync\Domain\BankProviderInterface`), адаптер — в `Infrastructure/` (`Infrastructure/Bank/Alfa/`).

Эталон: `ProductSkuUniquenessChecker`, `ProductSkuUniquenessCheckerDoctrine`, проверено 2026-09-13

---

## 6. Infrastructure: Query

Для сложных read-моделей — DBAL QueryBuilder, минуя ORM hydration.

| Что отдаёт запрос | Тип результата |
|---|---|
| Список для UI с пагинацией | `QueryBuilder` — обязательно для Pagerfanta |
| Агрегат, отчёт, проекция (SUM, GROUP BY) | readonly-DTO или `list<DTO>` |

Нетипизированный `array` из нового Query-класса — нельзя.

Направление сортировки: у **DBAL** `QueryBuilder` — строка `'ASC'`/`'DESC'`
(тип `?string`), у **ORM** `QueryBuilder` и в `#[ORM\OrderBy]` — `\SortDirection::Ascending`/
`Descending` (строка там — депрекейшен, гейт тестов падает). Перепутать в другую
сторону — `TypeError` в рантайме.

```php
final class ProductQuery
{
    public function __construct(private readonly Connection $connection) {}

    public function createByCompanyQB(string $companyId, ProductListFilter $filter): QueryBuilder
    {
        $qb = $this->connection->createQueryBuilder()
            ->select('p.id', 'p.name', 'p.sku', 'p.status')
            ->from('products', 'p')
            ->where('p.company_id = :companyId')
            ->setParameter('companyId', $companyId)
            ->orderBy('p.created_at', 'DESC');

        if ($filter->status !== null) {
            $qb->andWhere('p.status = :status')->setParameter('status', $filter->status->value);
        }

        if ($filter->search !== null) {
            $qb->andWhere('p.name ILIKE :search')->setParameter('search', '%'.$filter->search.'%');
        }

        return $qb;
    }
}
```

**Когда Query вместо Repository:** сложные JOIN · агрегации (COUNT, SUM, GROUP BY) · отчёты · нужны только скалярные данные

Эталон: `App\MarketplaceAnalytics\Infrastructure\Query\SnapshotListQuery::buildQueryBuilder()` — принимает `companyId`, отдаёт `QueryBuilder` под Pagerfanta; проверено 2026-12-12

---

## 7. Facade

```php
// src/Company/Facade/CounterpartyFacade.php (фрагмент)
final class CounterpartyFacade
{
    public function __construct(private readonly CounterpartyRepository $repository) {}

    /** @return list<CounterpartyChoiceDTO> */
    public function getSelectable(string $companyId, ?string $keepId = null): array { /* … */ }

    /**
     * @param list<string> $ids
     *
     * @return array<string, string> uuid => name
     */
    public function getLabelsByIds(string $companyId, array $ids): array
    {
        return $this->repository->getLabelsByIds($companyId, $ids);
    }
}
```

**Правила:** `final readonly class`, если нет изменяемого состояния, иначе `final class` · каждый метод-запрос принимает `companyId` · новый Facade — интерфейс `{Name}FacadeInterface` + `final` реализация, потребители зависят от интерфейса (unit-тест мокает интерфейс, без `bypass-finals`; образец — `MarketplaceAnalyticsFacadeInterface`) · принимает скаляры/DTO, не Entity чужого модуля · новый метод возвращает DTO, Enum или скаляры, не Entity · без бизнес-логики · минимальный публичный интерфейс

Эталон: `CounterpartyFacade`, проверено 2026-12-12

---

## 8. Формы с данными чужого модуля

> Только для существующих Twig-форм и админки. Новый клиентский экран — React и JSON API:
> `CLAUDE.frontend.md`, «Переход с Twig на React»; контракт — §25.

```php
// Controller: получить данные через Facade
$choices = $this->counterpartyFacade->getSelectable($companyId); // list<CounterpartyChoiceDTO>
$form = $this->createForm(CreateDealType::class, null, ['counterparty_choices' => $choices]);

// Form: ChoiceType, не EntityType
$builder->add('counterpartyId', ChoiceType::class, [
    'label'       => 'Контрагент',
    'placeholder' => 'Без контрагента',
    'choices'     => array_column($options['counterparty_choices'], 'id', 'name'), // name => id
]);

// Шаблон: имена по ID
$counterpartyNames = $this->counterpartyFacade->getLabelsByIds($companyId, $ids);
// {{ counterparty_names[deal.counterpartyId] ?? '—' }}
```

---

## 9. Tagged Services

```yaml
# config/services.yaml
App\Marketplace\Wildberries\CostCalculator\WbCommissionCalculator:
    tags: [{ name: 'app.marketplace.cost_calculator', priority: 110 }]

App\Marketplace\Wildberries\Application\Action\ProcessWbCostsAction:
    arguments:
        $costCalculators: !tagged_iterator app.marketplace.cost_calculator
```

```php
final class ProcessWbCostsAction
{
    /** @param iterable<CostCalculatorInterface> $costCalculators */
    public function __construct(private readonly iterable $costCalculators) {}

    public function __invoke(Sale $sale): void
    {
        foreach ($this->costCalculators as $calculator) {
            $calculator->calculate($sale);
        }
    }
}
```

В новом коде тег задаётся атрибутами, без `services.yaml`:
`#[AutoconfigureTag(self::TAG)]` на интерфейсе и `#[AutowireIterator(Interface::TAG)]`
у потребителя — образец `App\BankSync\Domain\BankProviderInterface` и
`App\BankSync\Infrastructure\Bank\BankProviderRegistry`.

Действующие теги — `ARCHITECTURE.md`, «Tagged Services — текущие группы».

**Когда:** набор однотипных обработчиков · новый обработчик = новый класс + тег (OCP)

Эталон: `WbCommissionCalculator`, `ProcessWbCostsAction` (yaml, легаси-модуль), `BankProviderInterface`, `BankProviderRegistry` (атрибуты); проверено 2026-12-12

---

## 10. Messenger: Message и Handler

> Примеры в разделе иллюстративные, не из кодовой базы.

### Выбор транспорта

| Транспорт | Когда | Примеры |
|---|---|---|
| `async_sync` | Внешние HTTP (marketplace, банк, email) | `SyncOzonListingCatalogMessage`, `SendEmailMessage` |
| `async_pipeline` | Локальная обработка, DB/CPU-heavy | `ProcessRawDocumentStepMessage`, `RecalcSnapshotsMessage` |
| `async_ads` | Ozon Performance polling (до 10 мин) | `FetchOzonAdStatisticsMessage` |
| `async_wb_finance` | Только WB financial report по дням, ретраи до 20 раз | `SyncWbFinancialReportDayMessage` |
| `ingest_fetch` | Ingestion: загрузка из внешнего источника | `RunSyncChunkMessage` |
| `ingest_normalize` | Ingestion: нормализация сырых записей | `NormalizeRawRecordMessage` |

Воркеры и текущий routing — `ARCHITECTURE.md`, «Messenger: транспорты и воркеры».

### Message

```php
final readonly class SyncReportMessage
{
    public function __construct(
        public string $companyId,
        public string $connectionId, // ID, не Entity
        public string $actorUserId,  // кто инициировал — явно
    ) {}
}
```

```yaml
# config/packages/messenger.yaml
App\Marketplace\Message\SyncReportMessage: async_sync
```

### Handler

```php
#[AsMessageHandler]
final class SyncReportMessageHandler
{
    public function __construct(
        private readonly ConnectionRepository $connectionRepository,
        private readonly SyncReportAction $action,
        private readonly EntityManagerInterface $em,
        private readonly LoggerInterface $logger,
    ) {}

    public function __invoke(SyncReportMessage $message): void
    {
        $context = ['companyId' => $message->companyId, 'connectionId' => $message->connectionId];

        $connection = $this->connectionRepository
            ->findByIdAndCompany($message->connectionId, $message->companyId);

        if ($connection === null) {
            $this->logger->warning('Соединение не найдено', $context);
            return;
        }

        $this->logger->info('Синхронизация отчёта: старт', $context);
        ($this->action)($connection, $message->actorUserId); // вызванный Action только persist()
        $this->em->flush();                                  // commit — у Handler: он точка входа
        $this->logger->info('Синхронизация отчёта: финиш', $context);
    }
}
```

**Правила:** нет `Request`/`Session`/`Security` · Entity загружать заново по ID из Message · commit делает Handler, вызванный Action не коммитит · старт и финиш — `info` с ID и `companyId` · исключения не глотать; `catch (\Exception)` → `error` → rethrow ради retry не писать: уровни и `Recoverable`/`Unrecoverable` — §23

Эталон: `SyncWbFinancialReportDayMessage`, `SyncWbFinancialReportDayHandler` (легаси-модуль; ветки исключений — §23), проверено 2026-12-12

---

## 11. Entity

```php
#[ORM\Entity]
#[ORM\Table(name: 'marketplace_month_closes')]
class MarketplaceMonthClose
{
    #[ORM\Id, ORM\Column(type: 'guid')]
    private string $id;

    #[ORM\Column(type: 'guid')]
    private string $companyId;

    #[ORM\Column(enumType: MarketplaceType::class)]
    private MarketplaceType $marketplace;

    #[ORM\Column]
    private string $status = 'open';

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct(string $id, string $companyId, MarketplaceType $marketplace)
    {
        Assert::uuid($id);
        Assert::uuid($companyId);
        $this->id          = $id;
        $this->companyId   = $companyId;
        $this->marketplace = $marketplace;
        $this->createdAt   = new \DateTimeImmutable();
        $this->updatedAt   = new \DateTimeImmutable();
    }

    public function close(): void
    {
        if ($this->status === 'closed') {
            throw new \DomainException('Месяц уже закрыт.');
        }
        $this->status    = 'closed';
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function reopen(): void
    {
        if ($this->status === 'open') {
            throw new \DomainException('Месяц уже открыт.');
        }
        $this->status    = 'open';
        $this->updatedAt = new \DateTimeImmutable();
    }
}
```

**Правила:** Entity создаёт сценарий под транзакцией точки входа (Action, Handler, Command, импорт), в тестах — Builder · инварианты защищаются в конструкторе и в методах изменения состояния (`close()`, `reopen()`) — это и есть место для правил агрегата · guard-методы бросают доменное исключение · нет Repository/Messenger/EntityManager внутри, другие агрегаты не меняются · ID — UUID v7: передаёт вызывающий код или конструктор генерирует при `?string $id = null`, переданный — `Assert::uuid()` · `DateTimeImmutable` везде

Пример упрощён: в настоящем `MarketplaceMonthClose` статус — enum, методы — `closeStage()`/`reopenStage()`. Эталон: `App\Budget\Entity\BudgetVersion` — `Assert::uuid()` для `id` и `companyId`, статус-enum, guard-методы `approve()`/`archive()`; проверено 2026-12-12

---

## 12. DTO

### Command DTO

```php
final readonly class CreateProductCommand
{
    public function __construct(
        public string $name,
        public string $sku,
        public ?string $barcode = null,
    ) {}

    public static function fromRequest(CreateProductRequest $request): self
    {
        return new self($request->name, $request->sku, $request->barcode);
    }
}
```

### Filter DTO

```php
final class ProductListFilter
{
    public string $companyId     = '';
    public ?ProductStatus $status = null;
    public ?string $search        = null;
    public int $page              = 1;
    public int $perPage           = 50;

    public static function fromRequest(Request $request): self
    {
        $f          = new self();
        $f->search  = $request->query->get('search');
        $f->status  = ProductStatus::tryFrom($request->query->get('status', ''));
        $f->page    = max(1, $request->query->getInt('page', 1));
        $f->perPage = min(200, $request->query->getInt('limit', 50));
        return $f;
    }

    public function withCompanyId(string $companyId): self
    {
        $clone            = clone $this;
        $clone->companyId = $companyId;
        return $clone;
    }
}
```

**Правила:** `readonly` для Command · Command строится из Request DTO (`fromRequest(CreateProductRequest)`), не из `Symfony\...\Request` · Entity как DTO не использовать

> Filter DTO выше — legacy-форма. В новом коде query-параметры принимает Request DTO с `#[MapQueryString]` (§25), ручной `fromRequest(Request $request)` не писать. Лимит сверх 200 новый код молча не обрезает, а отдаёт 422 (`site/src/CLAUDE.md`, «Производительность»).

---

## 13. Обработка ошибок

### Поток

Domain/Action бросает конкретное доменное исключение → ExceptionListener маппит класс в HTTP-статус и JSON → JSON-контроллер остаётся чистым, без try/catch (кроме технических кейсов: stream, lock, временный файл).

HTML-контроллер с Twig-формой может ловить **конкретное** доменное исключение и превращать его во flash или ошибку формы с redirect — иначе пользователь увидит 500 вместо сообщения:

```php
try {
    ($this->createProduct)($companyId, $command);
} catch (DuplicateSkuException $e) {
    $this->addFlash('danger', $e->getMessage());

    return $this->redirectToRoute('catalog_product_new');
}
```

`catch (\Throwable)` / `catch (\Exception)` ради flash — нельзя; если такой catch нужен технически — `logger->error` с `companyId` до flash.

### Доменное исключение

```php
// src/{Module}/Exception/DocumentNotFoundException.php
final class DocumentNotFoundException extends \RuntimeException
{
    public function __construct(string $documentId)
    {
        parent::__construct(sprintf('Документ %s не найден.', $documentId));
    }
}
```

- `final class`, имя — причина (`...NotFoundException`, `...ExpiredException`).
- extends `\RuntimeException` или `\DomainException`. В существующем коде встречается базовый `throw new \DomainException(...)` — в новом бросать именованный класс.
- Место — `src/{Module}/Exception/`.

### Формат ответа (новый код — только так)

```json
{ "error": { "code": "document_not_found", "message": "Документ не найден" } }
```

`code` — стабильный snake_case-идентификатор (фронт завязывается на него), `message` — человекочитаемое. HTTP-статус несёт семантику: 404 — нет сущности, 422 — нарушено бизнес-правило, 403 — нет доступа, 500 — инцидент.

### Инфраструктурная ошибка → доменная

```php
try {
    $this->em->flush();
} catch (UniqueConstraintViolationException) {
    throw new DuplicateSkuException($sku);
}
```

Техническое исключение инфраструктуры не протекает наружу — оборачивается в доменное на границе слоя.

### Антипаттерны

- `try/catch` с пустым телом — глотать исключения нельзя.
- `throw new \Exception('ошибка')` — только конкретные доменные классы.
- `return null` там, где сущность обязана существовать — бросай исключение.
- Бизнес-ошибки через try/catch в JSON-контроллере — маппинг делает ExceptionListener. В HTML-контроллере — только конкретное доменное исключение → flash/ошибка формы.

> Историческая версия раздела описывала поток «Controller ловит \DomainException → JSON 422» — устарела, в старом коде встречается, не применять в новом. Актуальные правила — `site/src/CLAUDE.md`, «Обработка ошибок».

---

## 14. Multi-tenancy: изоляция данных

### Entity

```php
#[ORM\Column(type: 'guid')]
private string $companyId; // string, не ManyToOne на Company
```

### Repository

```php
// ✅ всегда с companyId
public function findByIdAndCompany(string $id, string $companyId): ?Product
{
    return $this->findOneBy(['id' => $id, 'companyId' => $companyId]);
}

// ❌ IDOR — запрещено
public function findById(string $id): ?Product { return $this->find($id); }
```

### Controller

```php
$company = $this->activeCompanyService->getActiveCompany();
$product = $this->productRepository->findByIdAndCompany($id, $company->getId());
if ($product === null) {
    throw $this->createNotFoundException();
}
```

### Handler (нет сессии)

`companyId` передаётся через Message, не берётся из Security.

---

## 15. Doctrine Listeners

```php
#[AsDoctrineListener(event: Events::prePersist)]
#[AsDoctrineListener(event: Events::postUpdate)]
final class AuditLogListener // в {Module}/EventListener/, без implements EventSubscriber
{
    public function prePersist(PrePersistEventArgs $args): void
    {
        if (!$args->getObject() instanceof CashTransaction) {
            return;
        }
        // Новую сущность (AuditLog) добавлять через persist() здесь: в postPersist
        // INSERT уже выполнены, запись не попадёт в этот flush. flush() не вызывать!
    }
}
```

**Когда:** аудит · автообновление `updatedAt` · денормализация read-моделей

**Нельзя:** flush() · бросать исключения · зависеть от Request/Session напрямую (контекст запроса — через провайдер с запасным путём для воркера, как `AuditContextProvider`)

Эталон: `App\Cash\EventListener\AuditLogListener`, проверено 2026-12-12

---

## 16. Тесты

> Примеры в разделе иллюстративные, не из кодовой базы.

### Unit — Domain Policy

```php
final class ProductSkuPolicyTest extends TestCase
{
    public function testThrowsWhenSkuNotUnique(): void
    {
        $checker = $this->createMock(ProductSkuUniquenessChecker::class);
        $checker->method('isUnique')->willReturn(false);

        $this->expectException(\DomainException::class);
        (new ProductSkuPolicy($checker))->assertSkuIsUnique('SKU-001', 'company-uuid');
    }

    public function testPassesWhenSkuIsUnique(): void
    {
        $checker = $this->createMock(ProductSkuUniquenessChecker::class);
        $checker->method('isUnique')->willReturn(true);

        (new ProductSkuPolicy($checker))->assertSkuIsUnique('SKU-001', 'company-uuid');
        $this->addToAssertionCount(1);
    }
}
```

### Integration — Action с реальной БД

```php
final class CreateProductActionTest extends IntegrationTestCase // ядро и $this->em готовы в setUp()
{
    public function testCreatesProduct(): void
    {
        $action = self::getContainer()->get(CreateProductAction::class);

        $company = CompanyBuilder::aCompany()->withIndex(1)->build();
        $this->em->persist($company);
        $this->em->flush();

        $id = ($action)($company->getId(), new CreateProductCommand('Тест', 'TST-001'));

        $product = $this->em->find(Product::class, $id);
        $this->assertSame('TST-001', $product->getSku());
    }

    public function testThrowsOnDuplicateSku(): void
    {
        // создать первый → пытаться создать с тем же SKU
        $this->expectException(\DomainException::class);
        ($action)($companyId, new CreateProductCommand('Дубль', 'TST-001'));
    }
}
```

### Пирамида тестов

| Слой | Тип | Приоритет |
|---|---|---|
| Domain (Policy, ValueObject) | Unit | 🔴 Высокий |
| Application (Action) | Integration (`IntegrationTestCase`) | 🔴 Высокий |
| Facade | Unit на Facade или Functional через вызывающий код | 🟡 Средний |
| Controller | Functional (`WebTestCaseBase`) | 🟡 Средний |
| Infrastructure (Query) | Integration | 🟢 Низкий |

Базовые классы проекта — `App\Tests\Support\Kernel\IntegrationTestCase` и `WebTestCaseBase`.

Эталон: `ProductSkuPolicyTest`, `CompanyBuilder`, проверено 2026-09-13

---

## 17. Entity Builder

> Примеры в разделе иллюстративные, не из кодовой базы.

```php
// tests/Builders/Catalog/ProductBuilder.php
final class ProductBuilder
{
    public const DEFAULT_ID         = '33333333-3333-3333-3333-333333333333';
    public const DEFAULT_COMPANY_ID = '11111111-1111-1111-1111-111111111111';

    private string $id;
    private string $companyId;
    private string $name             = 'Тестовый товар';
    private string $sku              = 'TST-001';
    private ProductStatus $status    = ProductStatus::Active;

    private function __construct()
    {
        $this->id        = self::DEFAULT_ID;
        $this->companyId = self::DEFAULT_COMPANY_ID;
    }

    public static function aProduct(): self { return new self(); }

    public function withIndex(int $i): self
    {
        $c = clone $this;
        $c->id  = sprintf('33333333-3333-3333-3333-%012d', $i);
        $c->sku = sprintf('TST-%03d', $i);
        return $c;
    }

    public function withCompanyId(string $id): self { $c = clone $this; $c->companyId = $id; return $c; }
    public function withName(string $name): self    { $c = clone $this; $c->name = $name; return $c; }
    public function asArchived(): self              { $c = clone $this; $c->status = ProductStatus::Archived; return $c; }
    public function asDraft(): self                 { $c = clone $this; $c->status = ProductStatus::Draft; return $c; }

    public function build(): Product
    {
        $p = new Product($this->id, $this->companyId, $this->name);
        $p->setSku($this->sku);
        $p->setStatus($this->status);
        return $p;
    }
}
```

**Правила:** `private __construct()` · `with*()` всегда clone · `DEFAULT_*` константы · `withIndex()` для серийного создания · семантические методы (`asArchived()`) читаются как бизнес-фраза

Builder должен быть детерминированным: не использовать Faker, random-значения или случайные UUID. Он только создаёт объект и не обращается к БД, Symfony-контейнеру, HTTP-клиентам или внешним сервисам. Методы `with*()` валидируют аргументы, если для них существуют явные доменные ограничения.

---

## 18. Decision Matrix

### Куда положить код?

| Вопрос | Размещение |
|---|---|
| Обрабатывает HTTP? | `Controller/` |
| Оркестрирует бизнес-процесс? | `Application/{Verb}{Noun}Action` |
| Описывает правило предметной области? | `Domain/Policy` или `Domain/Service` |
| Неизменяемое значение? | `Domain/ValueObject/` |
| Простой SQL-запрос? | `Repository/` |
| Сложный SQL (отчёт, агрегация)? | `Infrastructure/Query/` |
| Общается с внешним API? | `Infrastructure/Api/` |
| Нужен другому модулю? | `Facade/` |
| Нужен всем модулям? | `Shared/` |

### Межмодульное взаимодействие

| Нужно | Решение |
|---|---|
| Прочитать данные другого модуля | `{Module}/Facade` → read-метод |
| Изменить данные другого модуля | `{Module}/Facade` → command-метод |
| Реагировать на событие | Messenger: dispatch из источника → Handler |
| Использовать Enum другого модуля | Напрямую (допустимо) |

### Sync vs Async

| Условие | Решение |
|---|---|
| < 2 сек, пользователь ждёт | Sync (Action) |
| > 2 сек или внешний API | Async (Messenger) |
| Побочный эффект (email, пуш) | Async |
| Нужен retry при падении | Async |
| Цепочка тяжёлых шагов | → Async, каждый шаг = Message |

---

## 19. OpenAPI / Nelmio

Инструмент: `nelmio/api-doc-bundle` + `zircote/swagger-php`. UI: `/api/doc`.

### Область

- Документируем: `src/{Module}/Controller/Api/`
- НЕ документируем: `/api/public/`, debug/admin-эндпоинты, Facade-методы

### Response DTO — когда есть `toArray()` со snake_case

```php
// ❌ #[Model(type: Dto::class)] даст неправильную схему
// ✅ Описать вручную
#[OA\Schema(
    schema: 'SnapshotResponse',
    required: ['id', 'company_id'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'company_id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
    ]
)]
final readonly class SnapshotResponse {}
```

### Вложенные ссылки — только `new Model(type: X::class)`

```php
// ❌ Nelmio не зарегистрирует схему
new OA\Property(property: 'cost', ref: '#/components/schemas/CostBreakdown'),

// ✅
new OA\Property(property: 'cost', ref: new Model(type: CostBreakdown::class)),

// ✅ массивы
new OA\Property(property: 'items', type: 'array', items: new OA\Items(ref: new Model(type: Dto::class))),
```

### Контроллер

```php
#[OA\Tag(name: 'Marketplace Analytics')]
final class SnapshotShowController extends AbstractController
{
    #[OA\Get(summary: 'Снэпшот по ID', tags: ['Marketplace Analytics'])]
    #[OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Response(response: 200, description: 'Найдено', content: new Model(type: SnapshotResponse::class))]
    #[OA\Response(response: 404, description: 'Не найдено')]
    #[Route('/api/marketplace-analytics/snapshots/{id}', methods: ['GET'])]
    public function __invoke(string $id): JsonResponse { /* логика не меняется */ }
}
```

### Чеклист нового эндпоинта

- [ ] `#[OA\Tag]` на классе, `#[OA\Get|Post|...]` с `summary` на методе
- [ ] `#[OA\RequestBody]` если принимает body
- [ ] `#[OA\Parameter]` для path/query (кроме `companyId` — из сессии, не документировать)
- [ ] Все HTTP-коды ответа включая 401, 422; тело ошибки — `content: new OA\JsonContent(ref: '#/components/schemas/Error')` (схема из `nelmio_api_doc.yaml`, не PHP-класс)
- [ ] Response-DTO имеет `#[OA\Schema]` с полями как в JSON
- [ ] Новый тег зарегистрирован в `nelmio_api_doc.yaml`
- [ ] Запущен `make api-types` (для `/api/account/v1/**` — `make front-api-types`), сгенерированный файл закоммичен

### TypeScript-контур

Клиент и правила запросов — `CLAUDE.frontend.md`, абзац «Данные»: запросы идут
через `apiFetch` из `site/assets/api/client.ts`. Типы генерируются из OpenAPI,
коммитятся в git, CI сверяет:

| API | Команда | Файл |
|---|---|---|
| `/api/**` | `make api-types` | `site/assets/api/schema.d.ts` |
| `/api/account/v1/**` (область `account`) | `make front-api-types` | `site/packages/api/src/generated/account-schema.d.ts` |

**Нельзя:** править сгенерированные файлы руками · использовать сырой `fetch()`.

### Анти-паттерны

```
#[Model(type: Dto::class)] при наличии toArray() со snake_case  — неправильная схема
Документировать companyId как query-параметр                    — он из сессии
Менять логику контроллера «заодно с документацией»             — отдельный PR
Строковый ref: '#/components/schemas/X' для PHP-классов        — Nelmio не зарегистрирует
```

Эталон: `SnapshotShowController`, проверено 2026-09-13

---

## 20. Событийная модель: Доменные события

Когда нужно уведомить другой модуль о факте — без прямого вызова его Facade.

```php
// src/Deals/Domain/Event/DealStatusChangedEvent.php
final readonly class DealStatusChangedEvent
{
    public function __construct(
        public string $dealId,
        public string $companyId,
        public DealStatus $oldStatus,
        public DealStatus $newStatus,
        public \DateTimeImmutable $occurredAt,
    ) {}
}
```

```php
// src/Deals/Entity/Deal.php
class Deal
{
    /** @var list<object> */
    private array $domainEvents = [];

    public function changeStatus(DealStatus $new): void
    {
        if ($this->status === $new) return;
        $old = $this->status;
        $this->status = $new;
        $this->domainEvents[] = new DealStatusChangedEvent($this->id, $this->companyId, $old, $new, new \DateTimeImmutable());
    }

    public function pullDomainEvents(): array
    {
        $events = $this->domainEvents;
        $this->domainEvents = [];
        return $events;
    }
}
```

```php
// src/Deals/Application/ChangeDealStatusAction.php
public function __invoke(string $dealId, string $companyId, DealStatus $new): void
{
    $deal = $this->dealRepository->findByIdAndCompany($dealId, $companyId)
        ?? throw new DealNotFoundException($dealId);

    $deal->changeStatus($new);
    $this->em->flush();

    foreach ($deal->pullDomainEvents() as $event) {
        $this->eventDispatcher->dispatch($event);
    }
}
```

**Правила:** события — `final readonly class`: ID, Enum, `DateTimeImmutable`, без Entity · `pullDomainEvents()` вызывать после `flush()` · подписчики в других модулях — `EventSubscriber` или `#[AsEventListener]`, не прямой вызов · тяжёлые необязательные подписчики (email) → dispatch через Messenger; обязательный эффект (пересчёт) — отметка в той же транзакции (§22, случай 3)

**Живой пример — Cash → Analytics.** `App\Cash\Domain\Event\CashTransactionsChanged(companyId)`
отправляют Action'ы Cash после `flush()` и пересчёта остатков (явный `dispatch`, без
`pullDomainEvents()`: событие про компанию, а не про одну сущность). Подписчик
`App\Analytics\Infrastructure\Cache\InvalidateSnapshotOnCashChangeListener`
(`#[AsEventListener]`) сбрасывает кэш дашборда. Обратную ссылку Cash → Analytics
запрещает гейт `test_cash_does_not_depend_on_analytics` в `ModuleBoundaryRules`.
Синхронный диспатчер годится только для последствий, которые можно потерять (кэш
истечёт сам); денежные последствия — Message через Doctrine-транспорт.

---

## 21. Оптимистичная блокировка

Защита от race condition при параллельных обновлениях одной Entity.

```php
// Entity
use Doctrine\ORM\Mapping as ORM;

class Document
{
    #[ORM\Version]
    #[ORM\Column(type: 'integer')]
    private int $version = 1;
}
```

```php
// Action: передавать version из запроса. Эталон: UpdateFinancialResponsibilityCenterAction (проверено 2026-12-12)
public function __invoke(string $id, string $companyId, int $expectedVersion, UpdateCommand $cmd): void
{
    $document = $this->repo->findByIdAndCompany($id, $companyId)
        ?? throw new DocumentNotFoundException($id);

    try {
        $this->em->lock($document, LockMode::OPTIMISTIC, $expectedVersion); // сверка с версией из запроса
        $document->update($cmd);
        $this->em->flush(); // без lock() сверялась бы только версия, загруженная в этом же запросе
    } catch (OptimisticLockException) {
        throw new \DomainException('Документ был изменён другим пользователем. Обновите страницу.');
    }
}
```

```php
// Controller: принимать version в теле запроса
// Request: { "version": 3, "name": "..." }
// Response 422 при конфликте версий
```

**Когда использовать:** Entity, которую могут редактировать несколько пользователей одновременно (документы, настройки). Не нужно для append-only Entity (транзакции, логи).

---

## 22. Idempotency: повтор запроса, сообщения и эффекта

Отдельной таблицы обработанных сообщений (`ProcessedMessage`) нет и не
вводится: ключ повтора живёт в самой записи. Правила — `CLAUDE.md`,
«Идемпотентность». Три разных случая, у каждого свой механизм.

**1. Повтор создания** (двойная отправка формы, retry HTTP, повтор сообщения).
Ключ задаёт вызывающий и закреплён unique в БД.

```php
// Форма: скрытое поле с UUIDv7, сгенерированным при показе формы (не при отправке).
// Образец — CashTransferNewController / CashTransferType (idempotencyKey).

try {
    $this->em->wrapInTransaction(fn () => $this->create($companyId, $key, $cmd));
} catch (UniqueConstraintViolationException $e) {
    // EM закрыт, транзакция откачена. Существующую запись ищем DBAL-запросом,
    // прежний UnitOfWork не используем.
    $id = $this->connection->fetchOne(
        'SELECT id FROM cash_transfer WHERE company_id = :c AND idempotency_key = :k',
        ['c' => $companyId, 'k' => $key],
    );
    if (false === $id) {
        // Сработал другой unique (например, нога перевода) — это не повтор.
        throw $e;
    }

    return CreateResult::duplicate((string) $id);
}
```

Внешний источник — естественный ключ `(company_id, import_source, external_id)`
(`uniq_cashflow_import`). Эвристический хеш (`dedupe_hash`: дата, сумма,
назначение) unique не делать: одинаковые законные операции бывают; дубли внутри
одной пачки отсекать множеством уже увиденных ключей в памяти пачки — проверка
в БД их не видит до `flush()`.

**2. Повтор обработки** (Messenger retry после падения). Сообщение несёт ID,
Handler сначала проверяет состояние; работа уже сделана — `info` и выход.
Многофазный Handler — захват статуса отдельным commit, обработка порциями,
финализация; зависший промежуточный статус снимается по таймауту.
Образец — `CashFileImportHandler`: захват `queued` → `processing` своим commit,
импорт пачками, финализация. Роль lease играет блокировка счёта
`CashImportAccountLock`: задание в `processing` при свободной блокировке
считается брошенным и продолжается, дедуп по количеству дописывает недостающее.

**3. Повтор эффекта** (событие или пересчёт после commit). `dispatch()` после
commit теряется при падении между ними, а повтор сценария уходит в ветку
«уже есть» и эффект не повторяет. Обязательный эффект — отметка в той же
транзакции, что и источник («период грязный», outbox-строка), и идемпотентный
потребитель, который снимает отметку. Пересчёт — замена окна под
`pg_advisory_xact_lock`, не прибавление дельты.

**Тесты:** повторный вызов → тот же результат и то же число строк; для
блокировок — два параллельных вызова; для случая 3 — падение между commit и
эффектом.

**Когда:** импорты из внешних систем · финансовые операции · формы создания
денежных записей · любой Handler с неотменяемыми эффектами. Не нужно для
read-only и чистых вычислений.

---

## 23. Логирование: выбор уровня (error vs warning)

> Правила уровней и запретов — `site/src/CLAUDE.md`, «Логирование».
> Здесь — как на практике выбрать `error` vs `warning` и не засорять GlitchTip.

### Главное правило

**В GlitchTip (Sentry) уходит только `ERROR`+** (см. `config/packages/monolog.yaml` — отдельный `sentry`-handler на `level: error`). Значит уровень — это не «насколько громко», а **«нужен ли человек»**:

| Уровень | Семантика | Идёт в GlitchTip? |
|---|---|---|
| `error` | Инцидент: нужно вмешательство человека (неустранимый сбой, баг, повреждение данных) | **Да** — создаёт алерт |
| `warning` | Нештатно, но **ожидаемо** и обрабатывается само (ретрай, 429, таймаут, невалидный вход, skip) | Нет — только файл/stderr |
| `info` | Бизнес-события (старт/финиш задачи, импорт завершён) | Нет |

Вопрос для выбора: **«если это сработает в 3 ночи — кого-то надо будить?»** Нет → `warning`, не `error`.

### Messenger Handler — канонический паттерн

Эталон: `App\Marketplace\Wildberries\MessageHandler\SyncWbFinancialReportDayHandler` (ниже — две его базовые ветки).

```php
try {
    // ... работа handler'а
} catch (MarketplaceTemporaryApiException $e) {
    // Ожидаемо и повторяемо → warning + Recoverable (Messenger сделает retry)
    $this->logger->warning('WB sync: temporary API failure, will retry.', [
        'company_id' => $message->companyId,
        'error' => $e->getMessage(),
    ]);
    throw new RecoverableMessageHandlingException($e->getMessage(), 0, $e);
} catch (MarketplaceBadRequestException $e) {
    // Неустранимо → error (нужен человек) + Unrecoverable (без retry)
    $this->logger->error('WB sync: non-retryable failure.', [
        'company_id' => $message->companyId,
        'error' => $e->getMessage(),
    ]);
    throw new UnrecoverableMessageHandlingException($e->getMessage(), 0, $e);
}
```

Исключение без `throw` — тоже паттерн, когда повтор Messenger не нужен:
- лимит API (`MarketplaceRateLimitException`): `warning`, handler сам планирует
  отложенное продолжение и делает `return` — без `Recoverable`;
- отказ, состояние которого уже записано (`MarketplaceAuthException`): `error` и
  `return` без `Unrecoverable` — иначе к error добавятся CRITICAL Messenger и
  запись в `failed`, три карточки GlitchTip на один отказ.

Антипаттерны (создают ложные алерты в GlitchTip):
- `error` на transient-сбое, который тут же ретраится → **это `warning`**.
- `error` на ожидаемом доменном условии («данные не готовы», «период не закрыт») → **`warning`** или `info`.
- `error` на невалидном входе с последующим `skip`/`return` → **`warning`**.

### Batch/циклы — агрегируй, не логируй по записи

```php
// ❌ N ошибок в GlitchTip из одного прогона
foreach ($rows as $row) {
    try { $this->process($row); }
    catch (\Throwable $e) { $this->logger->error('Row failed', ['id' => $row->id]); }
}

// ✅ Один error со сводкой (rate-limiter в before_send схлопнёт остаток, но не полагайся на него)
$failures = [];
foreach ($rows as $row) {
    try { $this->process($row); }
    catch (\Throwable $e) { $failures[] = ['id' => $row->id, 'error' => $e->getMessage()]; }
}
if ($failures !== []) {
    $this->logger->error('Batch finished with failures.', [
        'failed' => count($failures),
        'total' => count($rows),
        'sample' => array_slice($failures, 0, 5),
    ]);
}
```

> Первым шагом `before_send` (`SentryBeforeSend`) работает in-process rate-limiter (`SentryRateLimiter`): первые N одинаковых событий за окно проходят, остальные дропаются. Это страховка от заливки, **а не замена** агрегации в коде.

### HTTP 4xx — не инцидент

Клиентские 4xx (`404/403/405/422/…`) логируются **ниже `error`** через `framework.exceptions` (см. `config/packages/framework.yaml`) и в GlitchTip не попадают. Бросай **конкретные** подклассы (`NotFoundHttpException`, `UnprocessableEntityHttpException`, …), а не базовый `new HttpException(422, …)` — маппинг уровней идёт по классу.

### Секреты/PII

`before_send` (`EventScrubber`) чистит `extra`/`tags`/`request` по ключам, но это страховка. Не клади токены/пароли/ИНН/ФИО в context логов — см. запреты в `site/src/CLAUDE.md`, «Логирование».

Эталон: `SyncWbFinancialReportDayHandler`, `MarketplaceRateLimitException`, `MarketplaceTemporaryApiException`, `MarketplaceAuthException`, `MarketplaceBadRequestException`, `SentryRateLimiter`, `EventScrubber`, проверено 2026-12-12

---

## 24. Финансовые типы данных

### Источник истины для денежных сумм

Для денежных сумм использовать только существующий Value Object:

```php
App\Shared\Domain\ValueObject\Money
```

`Money` хранит:

- сумму как целое количество минорных единиц (`amountMinor`);
- валюту как трёхбуквенный код в верхнем регистре (`currency`);
- точность валюты через `Symfony\Component\Intl\Currencies`;
- Doctrine-представление через `MoneyAmountType` и `#[ORM\Embeddable]`.

Нельзя создавать второй `Money`, собственный формат суммы или локальный набор денежных helper-функций внутри отдельного модуля. Расширение возможностей выполняется в существующем Value Object либо отдельным типом с другой семантикой.

### Обязательные правила

1. **Никогда не использовать `float` для денег, ставок, процентов и промежуточных финансовых расчётов.**
2. Денежная сумма всегда передаётся вместе с валютой. Даже нулевая сумма является `0 RUB`, `0 USD` и т. п.
3. Входные decimal-значения передаются строкой: `'123.45'`, а не `123.45`.
4. Форматированное значение (`'1 234,56 ₽'`) не хранится в БД и не участвует в расчётах.
5. Суммы разных валют нельзя складывать, вычитать или сравнивать без явной конвертации.
6. Итоги по нескольким валютам сначала группируются по валюте. Общий итог допустим только после конвертации по явно заданному курсу.
7. Направление операции (поступление/выбытие, доход/расход) не определяется классом `Money`. Это отдельное бизнес-свойство операции.
8. Исключения `MoneyMismatchException` и `MoneyOverflowException` нельзя подавлять, заменять нулём или пропуском строки без фиксации ошибки импорта.

### Создание Money

| Источник | Фабрика | Пример |
|---|---|---|
| Уже известны точные минорные единицы | `Money::fromMinor()` | `Money::fromMinor(12345, 'RUB')` → `123.45 RUB` |
| CSV/XLSX, форма, API, decimal из внешней системы | `Money::fromString()` | `Money::fromString('1 234,56', 'RUB')` |

```php
use App\Shared\Domain\ValueObject\Money;

$price = Money::fromString('1 234,56', 'rub');
$fee   = $price->percentage('15');
$total = $price->add(Money::fromMinor(10000, 'RUB'));
```

```php
// ❌ float уже потерял точность до попадания в Money
$calculated = 0.1 + 0.2;
$amount = Money::fromString((string) $calculated, 'RUB');

// ✅ decimal остаётся строкой на всей границе ввода
$amount = Money::fromString('0.30', 'RUB');
```

`fromString()` принимает точку или запятую как десятичный разделитель и удаляет обычные и неразрывные пробелы. Недопустимое значение должно завершаться ошибкой валидации, а не преобразовываться в ноль.

`fromMinor()` применять только тогда, когда источник действительно передаёт минорные единицы. Нельзя передавать в него рубли/доллары и компенсировать ошибку ручным умножением в Controller или Action.

### Арифметика и округление

Для арифметики использовать методы `Money`:

| Операция | Метод |
|---|---|
| Сложение | `add()` |
| Вычитание | `subtract()` |
| Изменение знака | `negate()` |
| Модуль | `abs()` |
| Сравнение | `compareTo()` / `equals()` |
| Умножение | `multiply(string $factor, RoundingMode $mode)` |
| Процент от суммы | `percentage(string $percent, RoundingMode $mode)` |
| Умножение на дробь (НДС «из суммы», доля) | `multiplyByRatio(string $numerator, string $denominator, RoundingMode $mode)` |

Множитель и процент всегда передаются decimal-строкой:

```php
$commission = $revenue->percentage('17.5'); // 17,5%, не коэффициент 0,175
$quantityTotal = $unitPrice->multiply('3');
```

По умолчанию применяется `RoundingMode::HALF_UP`. Другой режим разрешён только когда он следует из конкретного бизнес-правила, договора или формата внешней системы. Выбранный режим должен быть явно передан и покрыт тестом.

Округление выполняется в определённой бизнес-правилом точке:

- если источник рассчитывает комиссию по каждой строке — округлять каждую строку;
- если правило задаёт процент от общего итога — сначала агрегировать, затем округлять;
- нельзя менять уровень округления ради совпадения итоговой суммы без описанного правила;
- нельзя повторно округлять уже полученный `Money` через строковое форматирование.

Ставка, процент, количество, курс валюты и коэффициент — **не Money**. Они хранятся и рассчитываются как отдельные точные decimal-значения. Если для них ещё нет утверждённого Value Object, нельзя временно использовать `float`: сначала согласовать тип и точность.

### Валюты и конвертация

`Money` разрешает арифметику только в одной валюте. `MoneyMismatchException` означает ошибку бизнес-сценария, а не необходимость автоматически выбрать курс.

Конвертация валют должна выполняться отдельным сервисом и содержать минимум:

- исходную и целевую валюту;
- decimal-курс без `float`;
- дату/время курса;
- источник курса;
- направление котировки;
- правило округления результата.

Исходная сумма, курс и сконвертированный результат должны сохраняться или быть воспроизводимыми для аудита. `Money::multiply()` само по себе не является операцией конвертации валюты, потому что сохраняет исходный код валюты.

### Поддерживаемая точность валют

Для известных валют количество знаков определяется через `Currencies::getFractionDigits()`:

| Валюта | Минорных знаков | Пример |
|---|---:|---|
| RUB, USD, EUR | 2 | `12345` → `123.45` |
| JPY | 0 | `12345` → `12345` |
| BHD | 3 | `12345` → `12.345` |

Текущая реализация технически использует масштаб `2`, если код отсутствует в Intl. Это fallback совместимости, **не бизнес-правило**. Новый код не должен считать любую строку из трёх букв поддерживаемой валютой только потому, что `Money` принял её.

До добавления отдельного каталога валют:

- для новых фиатных валют проверить поддержку кода и scale в Symfony Intl;
- неизвестную валюту не импортировать молча с двумя знаками;
- зафиксировать ошибку импорта и исходное значение для повторной обработки.

### Криптовалюты

Текущий `Money` нельзя автоматически применять для криптовалют:

- Symfony Intl может не знать требуемый scale;
- fallback `2` неверен для BTC, ETH, USDT и других активов;
- доступного диапазона PHP `int` может быть недостаточно при большом scale;
- трёхбуквенного кода недостаточно для описания сети и конкретного актива.

До утверждения отдельного решения криптовалютные суммы нельзя округлять до двух знаков или хранить через `float`. Нужен отдельный паттерн: каталог активов/сетей, scale, безопасный тип хранения и правила конвертации. Изменять `Money::fractionDigits()` точечно под одну криптовалюту запрещено.

### Doctrine и БД

В Entity денежное значение встраивается как `Money`:

```php
#[ORM\Embedded(class: Money::class, columnPrefix: 'amount_')]
private Money $amount;
```

Правила хранения:

- использовать существующий `MoneyAmountType`, не `FLOAT`, `REAL` или `DOUBLE PRECISION`;
- не дублировать рядом отдельные изменяемые поля `amount` и `currency`;
- обязательная сумма должна иметь заполненные amount и currency;
- для необязательной суммы оба значения должны быть одновременно `NULL` либо одновременно заполнены;
- SQL-агрегации выполняются по `amountMinor` и обязательно группируются/фильтруются по валюте;
- результат `SUM` проверяется на допустимый диапазон перед созданием `Money`;
- фактический SQL-тип, диапазон и преобразование определяет `MoneyAmountType` — локальное Doctrine-маппирование не копируется.

Сырой decimal из внешней системы можно сохранить в raw-документе для аудита, но рабочая денежная сумма создаётся через `Money` на этапе нормализации.

### API, Messenger и UI

В публичном JSON сумма передаётся decimal-строкой, чтобы JavaScript не потерял точность:

```json
{
  "amount": "1234.56",
  "currency": "RUB"
}
```

Нельзя отдавать денежное значение JSON-числом:

```json
{ "amount": 1234.56 }
```

Для очередей и межмодульных контрактов сумма и валюта передаются явно. Если контракт может быть прочитан не-PHP клиентом, минорные единицы также сериализуются строкой, чтобы избежать ограничения JavaScript `Number`.

`toDecimalString()` используется для канонического машинного представления. Локализованное отображение (`1 234,56 ₽`) выполняется отдельным formatter-сервисом только в Presentation-слое.

### Знак суммы

`Money` поддерживает положительные и отрицательные значения, но не определяет их бизнес-смысл. Каждый модуль должен иметь одну зафиксированную конвенцию:

- либо знак хранится в сумме;
- либо направление хранится отдельным Enum/флагом, а сумма остаётся неотрицательной.

Нельзя одновременно менять знак суммы и инвертировать направление операции. Конвенция должна быть одинаковой в импорте, Entity, отчёте и API и покрываться интеграционным тестом.

### Обязательные тесты

- `fromMinor()` и `fromString()` для RUB, JPY и валюты с тремя знаками;
- точка, запятая, пробел, неразрывный пробел, отрицательное значение;
- границы округления для положительных и отрицательных сумм;
- `add()`, `subtract()`, `multiply()`, `percentage()`, `negate()` и `abs()`;
- запрет арифметики разных валют;
- ноль в разных валютах;
- `PHP_INT_MAX`, `PHP_INT_MIN` и переполнение каждой арифметической операции;
- round-trip `fromString()` → `toDecimalString()`;
- Doctrine persist/hydrate round-trip;
- API-сериализация decimal-строкой;
- SQL-агрегация только внутри одной валюты;
- конвенция знака для каждого финансового модуля.

### Известные ограничения текущего Money

Эти ограничения не обходить локальным кодом. Для изменения требуется отдельная задача на сам Value Object и его тесты.

1. Неизвестная Intl валюта получает fallback scale `2`.
2. `add()`, `subtract()` и `negate()` не используют `createSafe()` и требуют отдельной проверки единообразной обработки overflow.
3. Для `multiply()`, `percentage()` и `multiplyByRatio()` промежуточный scale BCMath зафиксирован на `12`; у `multiplyByRatio()` аргументы — не более 12 знаков после точки, точность округления гарантирована при |знаменателе| < 10¹².
4. Деление — только как `multiplyByRatio()` (одно округление в конце); операций распределения остатка и конвертации валют нет.
5. Не определена модель точности и хранения криптовалют.

### Антипаттерны

```php
// ❌
$amount = (float) $request->request->get('amount');
$total = round($amount * 1.2, 2);

// ❌ разные валюты агрегируются в один итог
$total = $rub->add($usd);

// ❌ курс валюты представлен как Money
$rate = Money::fromString('92.50', 'RUB');

// ❌ Presentation-строка сохраняется в БД
$entity->setAmount('1 234,56 ₽');
```

```php
// ✅
$amount = Money::fromString($request->amount, $request->currency); // поля Request DTO валидированы как строки
$vat = $amount->percentage('20', RoundingMode::HALF_UP);
```

Эталон: `Money`, `MoneyAmountType`, `MoneyMismatchException`, `MoneyOverflowException`, проверено 2026-09-13

---

## 25. Request / Response DTO

> Примеры в разделе иллюстративные, не из кодовой базы.

Граница HTTP-слоя: вход — Request DTO, выход — Response DTO. `array` в сигнатуре
контроллера и `json_decode($request->getContent(), true)` в новом коде запрещены.

```
src/{Module}/Api/Request/    вход  — тело и query
src/{Module}/Api/Response/   выход — тело ответа
```

### Request DTO — тело запроса

```php
// src/Catalog/Api/Request/CreateProductRequest.php
#[OA\Schema(schema: 'CreateProductRequest', required: ['name', 'sku'])]
final readonly class CreateProductRequest
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 255)]
        public string $name,

        #[Assert\NotBlank]
        #[Assert\Regex('/^[A-Z0-9\-]+$/')]
        public string $sku,

        #[Assert\Length(max: 64)]
        public ?string $barcode = null,
    ) {}
}
```

```php
public function __invoke(#[MapRequestPayload] CreateProductRequest $request): JsonResponse
```

Десериализацию и валидацию делает Symfony: невалидное тело → 422 **до** входа в метод.
Ручной `fromRequest()` для body не писать — это дублирование `MapRequestPayload`.

### Request DTO — query-параметры

```php
// src/Catalog/Api/Request/ListProductsRequest.php
final readonly class ListProductsRequest
{
    public function __construct(
        public ?string $search = null,
        #[Assert\Positive]
        public int $page = 1,
        #[Assert\Range(min: 1, max: 200)] // потолок — site/src/CLAUDE.md, «Производительность»
        public int $limit = 50,
    ) {}
}
```

```php
public function __invoke(#[MapQueryString(validationFailedStatusCode: 422)] ListProductsRequest $query): JsonResponse
```

У `MapQueryString` код ошибки валидации по умолчанию — 404; 422 задавать явно.

`companyId` полем Request DTO быть не может: он берётся из сессии через
`ActiveCompanyService` и в OpenAPI не документируется (§14, §19).

### Response DTO

`toArray()` отдаёт **snake_case** — контракт для фронта. Схема пишется руками:
`#[Model(type: X::class)]` при наличии `toArray()` даёт неверные имена полей (§19).

```php
// src/Catalog/Api/Response/ProductResponse.php
#[OA\Schema(
    schema: 'ProductResponse',
    required: ['id', 'name', 'sku'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'name', type: 'string'),
        new OA\Property(property: 'sku', type: 'string'),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
    ]
)]
final readonly class ProductResponse
{
    public function __construct(
        private string $id,
        private string $name,
        private string $sku,
        private \DateTimeImmutable $createdAt,
    ) {}

    public static function fromEntity(Product $product): self
    {
        return new self(
            $product->getId(),
            $product->getName(),
            $product->getSku(),
            $product->getCreatedAt(),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id'         => $this->id,
            'name'       => $this->name,
            'sku'        => $this->sku,
            'created_at' => $this->createdAt->format(\DATE_ATOM),
        ];
    }
}
```

### Списочный ответ

Обёртку не изобретать — `data` + `meta`, meta берётся из готовой
`App\Shared\OpenApi\Schema\PaginationMeta`.

```php
#[OA\Schema(
    schema: 'ProductListResponse',
    required: ['data', 'meta'],
    properties: [
        new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: new Model(type: ProductResponse::class))),
        new OA\Property(property: 'meta', ref: new Model(type: PaginationMeta::class)),
    ]
)]
final class ProductListResponse {}
```

```php
return $this->json([
    'data' => array_map(static fn (ProductResponse $r) => $r->toArray(), $items),
    'meta' => ['total' => $p->getNbResults(), 'page' => $p->getCurrentPage(),
               'per_page' => $p->getMaxPerPage(), 'pages' => $p->getNbPages()],
]);
```

### Поток

```
HTTP body/query
  → Request DTO      (Assert-валидация, camelCase, Symfony мапит сам)
  → Command DTO      (§12; Request не уходит глубже Controller)
  → Action
  → Entity / Query
  → Response DTO     (fromEntity/fromRow → toArray() в snake_case)
  → JsonResponse
```

Request DTO живёт только в контроллере: Action принимает Command DTO (§12) или
скаляры. Это позволяет вызвать тот же Action из Console-команды и Handler'а,
где `Request` не существует.

### Ошибки валидации

`MapRequestPayload` при ошибке валидации отдаёт 422 с телом Symfony по умолчанию —
это **не** формат проекта `{"error":{"code","message"}}` (§13). Пока в модуле нет
`ExceptionListener`, переводящего `ValidationFailedException` в этот формат,
эндпоинт отдаёт два разных контракта ошибки. Образец слушателя:
`src/Cash/Infrastructure/Http/CashExceptionListener.php`.

### Правила

- Request/Response DTO — `final readonly class`, только скаляры, `enum` и вложенные DTO (пустой класс-схема под `#[OA\Schema]` — `final class`)
- Entity никогда не сериализуется в ответ напрямую и не принимается на вход
- `Assert`-атрибуты — на Request DTO, не в контроллере и не в Action
- Одна пара DTO — один эндпоинт; общий `ProductRequest` на create и update запрещён
  (разные обязательные поля → валидация становится ложью)
- Изменение Response DTO = изменение публичного контракта: `make api-types` и
  коммит `schema.d.ts` в том же Work item (§19)

### Анти-паттерны

```
json_decode($request->getContent(), true) в контроллере   — MapRequestPayload
array $payload в сигнатуре __invoke                       — Request DTO
fromRequest(Request $r) на body-DTO                       — дублирует MapRequestPayload
ручная проверка isset($data['x']) + return 400            — Assert + 422
return $this->json($entity)                               — Response DTO
companyId в Request DTO                                    — из сессии (§14)
Response DTO с camelCase в toArray()                      — контракт snake_case
```

Эталон: `PaginationMeta`, `CashExceptionListener`, проверено 2026-09-13

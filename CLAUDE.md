# CLAUDE.md — VashFinDir

> Читается Claude Code автоматически. Workflow, полномочия, стиль ответов и
> единая карта файлов с триггерами «когда читать» — `AGENTS.md`: он подключён
> строкой ниже и загружается вместе с этим файлом. Паттерны с кодом —
> `PATTERNS.md`, живые контракты — `ARCHITECTURE.md`.
> Здесь только backend-правила и то, чего нет в `AGENTS.md`.

@AGENTS.md

Это твой код: ты владеешь проектом.

## Workflow — `AGENTS.md`, здесь не дублируется

Ключевое: один вопрос Владельцу за задачу — «merge and deploy #N» на handoff
(§3.2); всё до handoff pre-authorized (§3.1); STOP только по списку §3.4.
`CLAUDE.md` ниже `AGENTS.md` и не может вводить ручной STOP, которого там нет.
Задача по React / TypeScript / Vite / вёрстке → прочитать `CLAUDE.frontend.md`;
правила ниже к фронту не применяются, workflow — тот же.

## Перед кодом

1. `ARCHITECTURE.md` — раздел `## Модуль <Имя>` затронутого модуля и сквозные
   разделы, которых касается задача (Messenger, Cron, конфигурация); весь файл
   не читать, карта — `grep -n '^## ' ARCHITECTURE.md`. Актуальные
   Facade-методы, Enum, Entity — оттуда и из кода; существующие контракты не
   выдумывать. В разделы писать только текущее состояние; история этапов
   («Stage N добавил…») — строкой в `docs/architecture/changelog.md`.
2. Модуль вывести из соседнего кода; спросить только при материальной
   неоднозначности.
3. Новый Facade, метод, Enum или Entity, однозначно следующий из ТЗ, — создать
   в scope и обновить `ARCHITECTURE.md` в том же Stage.
4. Нужен паттерн — соответствующий раздел `PATTERNS.md`.

## Legacy-зона

- Корневые `src/Entity/`, `src/Service/`, `src/Repository/`, `src/Controller/`
  пусты после переноса: новые файлы туда не создавать (гейт
  `ModuleBoundaryRules`). Код — в `src/{Module}/`, структура нового модуля —
  `docs/workflow/new-module.md`.
- Модули `Marketplace` (кроме листингов, себестоимости по датам и подключений),
  `MarketplaceAds`, `Ingestion` — легаси с 13.11.2026: только исправления, без
  которых ломается прод, и удаление. Правка там — HIGH-LOCAL: только когда
  прямо требуется задачей, с усиленными тестами и review; не STOP. Границы и
  новый контур — ADR от 2026-11-13 в `ARCHITECTURE.md`.

## Правила PHP

- Каждый файл начинается с `declare(strict_types=1)`; гейт
  `make site-cs-strict-types`. Ветку, созданную до миграции на strict_types,
  обновить из `master` до `make site-cs-fix`, иначе fixer впишет объявление в
  чужие файлы и включит там строгую проверку скаляров.
- Конструктор: `private readonly`, только constructor injection.

| Модификатор | Когда |
|---|---|
| `class` | Entity — Doctrine proxy наследуется, `final` это ломает |
| `final class` | Builder, Controller, Repository, Handler; Action, Facade, Query с изменяемым состоянием |
| `final readonly class` | DTO, Message, stateless-сервисы; Action, Facade, Query без изменяемого состояния |
| `enum` | без `final` — enum implicitly final |

### Entity

- ID — UUID v7. Его передаёт вызывающий код (Action, импорт — ради
  идемпотентности и дедупликации, Builder в тестах) либо генерирует конструктор
  при `?string $id = null`: `$id ?? Uuid::uuid7()->toString()`. Переданный ID —
  `Assert::uuid()`. `#[ORM\Table(name: ...)]` всегда.
- `string $companyId` без setter'а, `Assert::uuid()`; не `#[ManyToOne] Company`.
- Ссылки на чужие модули — `string $counterpartyId`, не `#[ManyToOne]`.
- Entity защищает свои инварианты в конструкторе и в методах изменения
  состояния (`close()`, `replaceSplits()`, `changeStatus()` с доменным
  событием). Внутри Entity нельзя: Repository, сервисы, Messenger, EntityManager,
  изменение других агрегатов.
- `DateTimeImmutable`, не `DateTime`. Паттерн — `PATTERNS.md` §11.

### IDOR — проверяется в ревью первым

- Каждый метод-запрос Repository принимает `string $companyId` либо ненулевой
  объектный `$company`. Компания внутри DTO ограничением не считается.
- Контроллер: `$this->activeCompanyService->getActiveCompany()` до обращения к
  данным. `$repo->find($id)` без компании — запрещено.
- Машинно: `site/tests/PHPStan/Rules/RepositoryCompanyScopeRule.php` ловит
  публичные `find*`/`get*`/`count*`/… без параметра компании в репозиториях
  сущностей, принадлежащих компании. Единственное санкционированное исключение —
  `@companyScopeExempt <причина>` в docblock.
- В контроллерах: `ControllerUnscopedFindRule` ловит `find()`/`findAll()`
  сущности компании, `ControllerEntityArgumentRule` — сущность компании
  аргументом действия (Entity value resolver грузит её без компании).
- Правила — эвристика: не видят неиспользуемый параметр, владение глубже одного
  уровня, сам `Company`, `findBy()`/`findOneBy()` в местах вызова и вызовы вне
  контроллеров.
  Зелёный гейт не отменяет ручную проверку. Паттерн — `PATTERNS.md` §14.

### Слои

| Слой | Правила | `PATTERNS.md` |
|---|---|---|
| Controller | один action, `__invoke`, `#[Route]`-атрибуты, только HTTP in/out | §2 |
| Action | `final`, `__invoke`, без `Request`/`Response`; граница транзакции — `flush()` / `wrapInTransaction()` здесь (а также в MessageHandler и консольной Command, см. «Транзакции») | §3 |
| Facade | единственная точка входа между модулями; чужие `Service/`, `Repository/`, `Infrastructure/`, `Application/` не импортировать, кроме `Application/DTO` — это типы контракта Facade; проверяется `site/tests/Architecture/ModuleBoundaryRules.php`; новый Facade или метод → `ARCHITECTURE.md`. Новый Facade — интерфейс `{Name}FacadeInterface` + `final` реализация, потребители зависят от интерфейса (образец — `MarketplaceAnalyticsFacadeInterface`). Новый метод Facade возвращает DTO, Enum или скаляры, не Entity; существующие методы с Entity не переделывать без задачи | §7 |
| Message / Handler | `readonly class` со scalar ID; routing в `config/packages/messenger.yaml`; ровно один транспорт — таблица в `site/src/CLAUDE.md`; Handler без `Request`/`Session`/`Security` | §10 |
| Формы | новый клиентский экран — React и JSON API, не Symfony Form (`CLAUDE.frontend.md`, «Переход с Twig на React»); в существующих формах — `ChoiceType` с данными из Facade, не `EntityType` с чужой Entity | §8, §25 |

Воркеры и текущий routing — `ARCHITECTURE.md`, «Messenger: транспорты и
воркеры». Изменение `messenger.yaml` — HIGH-LOCAL: проверить routing,
retry/failure, совместимость сообщений, усиленный review; без STOP.

### Транзакции

- `flush()` и `wrapInTransaction()` — только в Action, MessageHandler и
  консольной Command. В ORM 3 `flush()` сохраняет весь UnitOfWork, поэтому
  `flush()` в сервисе или Repository молча сохраняет чужие незавершённые
  изменения.
- Транзакцией сценария владеет точка входа: Action, вызванный контроллером;
  MessageHandler; консольная Command. Action, Facade и сервис, вызванные из
  другой точки входа, только `persist()`/`remove()` и сами не коммитят. Метод
  Facade, меняющий данные, пишет в `ARCHITECTURE.md`, кто коммитит.
- Запрещён частичный commit сценария, а не повторный `flush()`: несколько
  `flush()` внутри одной транзакции допустимы, когда следующий шаг читает
  записанное из БД (пересчёт регистра, освобождение unique-кода).
- Голый `flush()` — сценарий меняет один агрегат. `wrapInTransaction()` —
  сценарий пишет больше одного агрегата, смешивает ORM и DBAL, берёт
  advisory/`FOR UPDATE`-блокировку или пересчитывает производные данные
  (регистр ОПиУ, остатки). `pg_advisory_xact_lock` и `FOR UPDATE` вне явной
  транзакции снимаются сразу после запроса.
- Многофазный Handler (захват → обработка → финализация, каждая фаза своим
  commit) допустим, если фазы названы в коде, каждая идемпотентна и есть выход
  из зависшего промежуточного статуса (таймаут/lease).
- Блокировки берутся в одном порядке: источник раньше производных (строка
  транзакции ДДС → регистр ОПиУ), внутри уровня — компания → счёт → день;
  несколько ключей одного уровня — отсортированными. Порядок модуля — в
  `ARCHITECTURE.md`. HTTP к внешним системам — вне транзакции.
- После исключения внутри `wrapInTransaction()` EntityManager закрыт: сценарий
  повторяется целиком со свежим EM, прежний UnitOfWork не продолжается.
- Производные данные — в той же транзакции, что источник, либо через отметку
  «период грязный», записанную в той же транзакции. Обязательный побочный
  эффект (событие, пересчёт) не держится на `dispatch()` после commit: падение
  между ними его теряет.
- DBAL через соединение EntityManager участвует в его транзакции и
  откатывается вместе с ней. Журнал или статус, который должен пережить откат,
  пишется после завершённого rollback отдельной транзакцией.
- Пакет больше 100 записей: сервис отдаёт порции (генератор или callback на
  порцию), `flush()` и `clear()` вызывает Action/Handler/Command каждые N
  записей. Повтор упавшей порции безопасен. `clear()` в ORM 3 отсоединяет всё:
  нужные дальше ссылки (компания, счёт, job) перечитать или отсоединять
  адресно.
- Сервис и Repository только меняют сущности, `persist()` и `remove()`.

### Идемпотентность

- Инвариант «ровно один» держит БД: unique или частичный unique
  (PostgreSQL 15 — `NULLS NOT DISTINCT`). Check-then-insert без unique — гонка.
- Ключ повтора задаёт вызывающий: скрытый UUIDv7 в форме — он же ID
  создаваемой записи или `idempotency_key` (образец — `CashTransfer`); внешний
  источник — `(company_id, import_source, external_id)`. UUID, сгенерированный
  заново на каждый retry, дедупликации не даёт.
- Повтор возвращает исходный результат: на `UniqueConstraintViolation` —
  поиск существующей записи через DBAL после rollback, не HTTP 500.
- Распределение остатка (документы ОПиУ из транзакции ДДС, сопоставление с
  планом) — `SELECT … FOR UPDATE` источника до проверки остатка, внутри
  `wrapInTransaction()`.
- Пересчёт производных — замена окна под `pg_advisory_xact_lock`, а не
  прибавление дельты.
- Эвристический хеш (`dedupe_hash`) не делать unique: одинаковые законные
  операции существуют. Дубль внутри одной пачки ловить в памяти пачки.
- Сценарию с ключом повтора — тест «повторный вызов → тот же результат и
  то же число строк»; сценарию с блокировкой — тест конкурентного вызова.
  Паттерн — `PATTERNS.md` §3, §22.

## Глобальные запреты

```
dump() / dd() / var_dump()                — нельзя в коммитах
new SomeService()                         — только constructor injection
flush() в Repository / Service / Controller — только Action, Handler, Command
хардкод секретов / URL / API-ключей       — только через .env
бизнес-логика в Controller                — вынести в Action
Repository / сервисы / EM внутри Entity   — Entity держит только свои инварианты
import Service/Repository чужого модуля   — только через Facade
import Application/ чужого модуля         — только Application/DTO
#[ManyToOne] на Entity чужого модуля      — только string $entityId
EntityType с чужой Entity в формах        — только ChoiceType + Facade
SELECT * в raw SQL                        — явное перечисление колонок
циклические зависимости между модулями    — нельзя
операции ОПиУ из Ingestion                — модуль их не создаёт, гейт ModuleBoundaryRules
getRepository() чужого модуля             — только через Facade
```

## Тесты — минимум

| Сделано | Написать в том же Stage |
|---|---|
| Новый Action | happy-path тест + 1 негативный |
| Новый Domain Policy | unit-тесты на все ветки |
| Новая Entity | Builder в `tests/Builders/{Module}/` |
| Исправление бага | регрессионный тест, красный на старом коде и зелёный на новом |
| Новый Facade-метод | functional-тест через вызывающий код или unit на Facade |

Work item без нужных тестов не завершён. Паттерны — `PATTERNS.md` §16, §17.

## Правила, которые грузятся при работе с `site/src`

`site/src/CLAUDE.md` (подгружается автоматически, когда открыт файл из
`site/src`): транспорты Messenger, новый модуль, обработка ошибок,
логирование, производительность. Меняешь `messenger.yaml` или пишешь
Handler, не открывая `site/src`, — прочитать этот файл явно.

## Гейты качества

| Команда | Что |
|---|---|
| `make site-stan` | PHPStan level 8, baseline `site/phpstan-baseline.neon` |
| `make site-cs-check` | PHP CS Fixer `@Symfony` + risky |
| `make site-cs-strict-types` | только `declare_strict_types` |
| `make site-cs-twig` | twigcs по `site/.twigcs.php` + `lint:twig`; конвенции — `docs/workflow/twig-conventions.md` |
| `make site-test-unit` / `make site-test` | unit / полный набор |

- Baseline только сокращать. Рост блокирует CI; осознанный рост — метка
  `[baseline-grow]` в заголовке PR. `make site-stan-baseline` начисто стирает
  ratchet — не использовать вместо починки.
- Новый гейт (PHPStan/PHPat-правило) вводится одним PR вместе с baseline своих
  текущих нарушений: метка `[baseline-grow]`, в описании PR — идентификатор
  правила и число записей. Это не регресс; рост по другим идентификаторам в
  том же PR не допускается. Дальше записи нового правила только сокращаются.
- Красный baseline до задачи — не регресс и не индульгенция: проверять
  изменённые файлы точечно и записать факт с цифрой.
- Устройство гейтов, обязательные job'ы и branch protection —
  `docs/maintenance/quality-gates.md`.

### Правило без гейта — правило ревью

Правило из этого файла либо проверяется машинно, либо проверяется только в
ревью — и это надо знать. Сейчас машинно: `strict_types`, CS, границы модулей и
легаси-зона (`ModuleBoundaryRules`), область компании в Repository
(`RepositoryCompanyScopeRule`) и в контроллерах (`ControllerUnscopedFindRule`,
`ControllerEntityArgumentRule`), `flush()` вне Action/Handler/Command
(`FlushOutsideTransactionBoundaryRule`), `EntityType` с чужой сущностью
(`ForeignEntityTypeRule`), `(float)` от сумм в Cash (`MoneyFloatCastRule`),
routing каждого сообщения (`MessengerRoutingTest`), синхронность маппинга со схемой
после миграций (`SchemaInSyncWithMigrationsTest`), PHPStan level 8 с baseline.
Остальное — ревью. Из «Транзакций» и «Идемпотентности» гейт видит только место
`flush()`/`wrapInTransaction()` по имени класса; владение транзакцией
вложенным Action, блокировка вне транзакции, порядок блокировок, `dispatch()`
до commit и ключ повтора — только ревью. Правило, которое нарушает больше половины существующего кода, не
игнорируется и не применяется молча: его пересматривают (меняют формулировку
или вводят гейт с baseline) отдельным PR в правила.

## Практики

- Сначала подтвердить дефект в данных, потом трогать код. Сообщение о проде
  описывает симптом; если данные дефект не подтверждают — сказать и остановиться.
- Замеры «до» снимать до изменения: счётчики, суммы денежных полей, инварианты.
  После прогона восстановить их нечем.
- Миграции с данными — `docs/workflow/data-migrations.md`. Необратимая миграция
  требует бэкапа и явного упоминания в запросе «merge and deploy».
- После деплоя миграции сверить эффект, счётчики «до», инварианты, висячие
  ссылки. Расхождение сначала объяснить, потом докладывать.


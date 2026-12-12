# Гейты качества: устройство и история

Правила — `CLAUDE.md`, «Гейты качества». Здесь то, что нужно, когда гейт
красный или меняется CI.

## PHPStan

`make site-stan` — PHPStan level 8 по `site/src` и `site/tests`; исключения
перечислены в `site/phpstan.dist.neon`. Расширения читают контейнер из
`var/cache/test`, поэтому таргет сначала прогревает его сам. Таргета `make stan`
без префикса нет.

**Лимит памяти — `--memory-limit=2G`** (скрипты `stan` и `stan:baseline` в
`site/composer.json`). С 1G воркер на частично холодном кеше упирался в потолок:
10.11.2026 локальный холодный прогон показал пик ~1,01 ГБ, в CI PR #2960 падал
`Child process error: … reached configured PHP memory limit` без единой ошибки
анализа. Такое падение — окружение, а не код: поднимать лимит, а не искать
нарушение.

**Baseline** `site/phpstan-baseline.neon` — зафиксированный долг, а не свалка.
На момент внедрения (2026-08) в нём 3689 записей, из них 118 нарушений границ
модулей и 51 метод-запрос Repository без `companyId`. Рост блокирует
`site/bin/phpstan-baseline-guard.sh` в CI: сравнивается мультимножество
записей `(path, identifier, message)`, а не агрегаты, поэтому «удалил одну
старую, добавил одну новую» тоже ловится. Переименования файлов учитываются:
CI передаёт guard'у карту `git diff -M --name-status --diff-filter=R` от базы,
и `site/bin/phpstan-baseline-rename.php` переписывает записи **базы** под новые
пути и полные имена классов (включая второстепенные классы в перенесённых
файлах, формы `\\`/`\\\\` и пути анонимных классов `…\.php:NN`). Текущий baseline
не трогается, поэтому новая ошибка или рост count в перенесённом файле
по-прежнему роняют проверку, а сам перенос — нет. Если переписывание склеивает две
разные записи базы в один ключ, helper отказывает: сумма count спрятала бы рост одной из них. Осознанный рост проводится меткой
`[baseline-grow]` в заголовке PR. Перегенерация начисто
`make site-stan-baseline` стирает ratchet и делает регресс неотличимым от долга.

Машинные правила поверх PHPStan:

- `site/tests/Architecture/ModuleBoundaryRules.php` — запрет зависеть от
  `Service/`, `Repository/`, `Application/` (кроме `Application/DTO`) и
  `Infrastructure/` чужого модуля; легаси-зона держится пустой. Код провайдеров
  `App\Marketplace\{Ozon,Wildberries}` закрыт для чужих модулей целиком, а
  провайдеры не зависят друг от друга; Ingestion не зависит от `App\Finance`,
  Finance — от сообщений и событий Ingestion.
- `site/tests/PHPStan/Rules/RepositoryCompanyScopeRule.php` — методы-запросы
  Repository без параметра компании; исключение `@companyScopeExempt <причина>`.
- `ControllerUnscopedFindRule`, `ControllerEntityArgumentRule` — в контроллерах
  `find()`/`findAll()` и аргумент-сущность компании (IDOR).
- `FlushOutsideTransactionBoundaryRule` — `flush()` только в `*Action`,
  `*Handler`, `*Command`; фикстуры и тесты вне правила.
- `ForeignEntityTypeRule` — `EntityType` только с сущностью своего модуля.
- `MoneyFloatCastRule` — `(float)` от `get*Amount*()` в `App\Cash`.
- `site/tests/Unit/Config/MessengerRoutingTest.php` — каждое сообщение с
  handler'ом на ровно одном известном транспорте.
- `MoneyFloatCastRule` введён на этапе 3 плана Cash (0 нарушений), остальные
  правила и `MessengerRoutingTest` — на этапе 4 (14.10.2026) с baseline текущих
  нарушений; записи их идентификаторов дальше только сокращаются.
- `spaze/phpstan-disallowed-calls` — `dump`, `dd`, `var_dump`, `print_r`,
  `die`, `exit`; записей в baseline нет.

Известная ловушка тестов: `createMock` для `final` класса даёт
`property.unresolvableNativeType`, и пересечение `X&MockObject` не помогает —
подтипа у final быть не может. Дешевле изменить дизайн (вынести зависимость,
как в PR #2442), чем растить baseline.

## PHP CS Fixer

`make site-cs-check` — `@Symfony` + `@Symfony:risky` по `site/src` и
`site/tests`. Коммит `73a37a22` вычистил его целиком; на 2026-08-30 гейт
зелёный (`Found 0 of 2363`, exit 0, перепроверено с `--using-cache=no` —
тёплый кэш даёт ложную зелень).

`make site-cs-strict-types` сохранён отдельно, потому что даёт однозначный ответ
про одно правило: при красном `cs:check` по любой другой причине `exit 8` не
различает норму и регресс `declare_strict_types`. Вне охвата: три файла в
`site/config` и `site/public/index.php` (точки входа и конфиги) и
`site/migrations` (объявление у файлов есть, но гейтом они не покрыты).

Ветки, созданные до миграции на strict_types, перед `make site-cs-fix`
обновлять из `master`: иначе fixer массово допишет объявление в посторонний
diff, а это не форматирование — для скалярных вызовов включается строгая
проверка вместо приведения.

## Депрекейшены Doctrine

PHPUnit-расширение `site/tests/Support/DoctrineDeprecations/` (подключено в
`site/phpunit.xml`): deprecation из `doctrine/deprecations` с ссылкой, которой
нет в `baseline.php`, в конце прогона даёт PHPUnit warning раннера, и прогон
падает (`failOnPhpunitWarning` по умолчанию). Работает в любом наборе — unit,
integration, каждом functional-шарде; шард, не дошедший до кода, просто молчит.

Обычный `failOnDeprecation` их не видит: Doctrine вызывает `@trigger_error`,
а PHPUnit подавленные депрекейшены отбрасывает. Расширение до загрузки ядра
переключает Doctrine на PSR-логгер без `trigger_error`; `DOCTRINE_DEPRECATIONS`
от FrameworkBundle после этого ничего не меняет.

Отчёт по каждой новой ссылке: пакет, текст, `вызов` — первая строка кода
проекта в стеке, `в vendor` — где сработал trigger, `тест` — где впервые
(для `setUpBeforeClass` — `suite …`). Doctrine дедуплицирует по ссылке, поэтому
показано только первое срабатывание.

Гранулярность — ссылка: гейт ловит новые **виды** депрекейшенов, а не новые
вызовы известных; пока ссылка в baseline, новый `orderBy(…, 'ASC')` пройдёт.
Baseline только сокращается: исправили все вызовы — удалите строку. Новая
ссылка от `composer update` (vendor→vendor) — в baseline с пояснением.
Тесты с `#[RunInSeparateProcess]` гейт не видит. Падение идёт через
`@internal` `Event\Facade::emitter()` PHPUnit 11.5: после обновления PHPUnit
перепроверить внедрённым `Deprecation::trigger()` в пробном тесте (exit 1).

## Синхронность схемы БД с маппингом

`site/tests/Integration/Shared/Doctrine/SchemaInSyncWithMigrationsTest` (набор integration):
на БД, накатанной миграциями, `SchemaTool::getUpdateSchemaSql()` по всем сущностям проекта
(без `tests/Fixtures`) должен быть пуст. Исключений нет: расхождение закрывается миграцией или
описанием в маппинге.

Без гейта `doctrine:migrations:diff` копил ложные расхождения (409 строк на 03.11.2026), и
сгенерированная миграция удаляла живые таблицы, ключи и частичные уникальные индексы. Что
делать при падении — в docblock теста; устройство — `ARCHITECTURE.md`, «Схема БД: миграции —
источник истины».

## Twig

`make site-cs-twig` — `twigcs` (конфиг `site/.twigcs.php`, ruleset
`site/tests/Twigcs/Ruleset.php`: Official без `LowerCaseVariable`) и
`bin/console lint:twig templates`. Введён 07.11.2026 с нулём нарушений
(`docs/tasks/twig-ui-systematization/`): 2286 исходных нарушений — 650 snake_case
снято правилом, остальное исправлено. Порог `error`: предупреждения unused
variable/macro не выводятся и не блокируют — без резолвера include/extends они
ложные. Фиксера у twigcs нет; переносы строк допустимы только внутри хэша и
списка аргументов функции, не вокруг операторов. CI — `.github/workflows/twig-lint.yml`,
отдельный workflow вне цепочки `deploy.yml`; в required checks не входит
(решение Владельца отдельно). Компиляция шаблонов дополнительно проверяется
`cache:clear` при сборке prod-образа.

## Branch protection на `master`

> **С 10.11.2026 репозиторий приватный, а на бесплатном тарифе GitHub защита
> веток для приватных репозиториев недоступна** (API отвечает «Upgrade to
> GitHub Pro»). Правила ниже сейчас не действуют, merge ничем не
> заблокирован. Выпуск (`release-manifest` в `deploy.yml`) ждёт unit, CS,
> `🔬 Static analysis`, integration/functional, SPA-проверки и миграции на пустой
> БД: красный гейт останавливает деплой, но не merge — прогоны PR проверять до
> merge.

Обязательные проверки заданы в защите ветки, а не в коде: `🔬 Static analysis`,
`🎨 PHP code style`, `🧪 Unit tests`. Красная — блокирует merge.
Integration- и functional-тесты остаются советующими.

**Имя job'а в `.github/workflows/deploy.yml` — контракт с защитой ветки.**
Переименовал job — обязательная проверка со старым именем больше не появится,
и PR встанет навсегда. Список обязательных проверок обновляется в том же PR,
что меняет имена.

**Матричный job обязательным сделать нельзя.** Проверено на docs-only PR #2388:
при требовании `🧪 Integration tests` и трёх `🧪 Functional tests N/3` PR
заблокировался навсегда. Когда матричный job пропускается по `if:`, GitHub
публикует один check с нераскрытым шаблоном `🧪 ${{ matrix.name }}`, а не три
раскрытых имени; требуемые контексты остаются `pending`. Чтобы сделать эти
тесты обязательными, матрицу нужно сначала развернуть в отдельные job'ы со
статическими именами.

Пропуск обычного job'а безопасен: workflow запускается на каждый PR
(`paths`-фильтра на уровне `on:` нет), check появляется всегда, а пропущенный
GitHub засчитывает как пройденный. Поэтому фронтенд-only и docs-only PR не
блокируются тремя обязательными проверками.

Защита не распространяется на админов. Аварийный обход существует, но
пользоваться им вместо починки — то же, что перегенерировать baseline вместо
исправления ошибки.

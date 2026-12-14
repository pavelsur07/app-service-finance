# cashflow-report-rub — handoff

**Branch:** `feat/cashflow-report-rub` · **PR:** https://github.com/pavelsur07/app-service-finance/pull/3231 · **CI:** см. PR

## Summary of stages
- Stage 1 — курсы ЦБ РФ в базе: таблица `fx_rate`, клиент ЦБ, `app:cash:fx-rates:sync`, cron `17 */6 * * *`,
  `CashFacade::getFxRateTable()`.
- Stage 2 — расчёт отчёта ДДС в рублях: потоки по курсу на дату операции, сальдо по курсу на дату остатка,
  курсовая разница, пара перевода по курсу сделки, остатки счетов и контроль, откат без курса.
- Stage 3 — страница: переключатель «В рублях / По валютам», строка «Курсовая разница», блок «Остатки по
  счетам», предупреждения контроля и причина отката.
- Handoff — правки итоговых ревью (ниже), слияние с master (конфликт только в журнале контрактов).

## Files changed
- `site/src/Cash` — `FxRateTable`, `RubValuedTransferLeg`, `SyncFxRatesAction`, `SyncFxRatesCommand`,
  `CbrRateClient`, `FxRateStore`, два исключения ЦБ; `CashFacade`, `CashReportQuery`, `CashSchemaExtension`,
  два DTO отчёта.
- `site/src/Report` — `CashflowRubValuation`, `FxRateMissingException`; `CashflowReportBuilder`,
  `CashflowReportParams`, `CashflowReportRequestMapper`.
- `site/src/Finance/Controller/ReportCashflowController.php`.
- `site/templates/report/cashflow.html.twig`, `cashflow/_filters`, `_table`, `_macros`, новый `_balances`.
- `site/migrations/Version20261213160000.php`, `site/config/services.yaml`, `services_test.yaml`,
  `docker/cron/app.cron`.
- Тесты: `tests/Unit/Cash`, `tests/Unit/Report/Cashflow`, `tests/Integration/Cash/Fx`,
  `tests/Integration/Cash/Facade`, `tests/Functional/Finance`, `tests/Support/Cash/CbrXml.php`.
- `ARCHITECTURE.md`, `docs/architecture/changelog.md` (2.311–2.313), документы задачи.

## Migrations
- `Version20261213160000` — reversible: создаёт пустую таблицу `fx_rate (currency, rate_date, rate)`,
  `down()` её удаляет; существующие данные не затрагиваются. Номер версии раньше уже применённой на проде
  `Version20261213190000` — Doctrine выполняет невыполненные версии независимо от порядка.

## Public API / contract changes
- Публичное API и JSON-выгрузка отчёта не менялись.
- `CashFacade`: новые `getFxRateTable()`, `listRubValuedTransferLegs()`; у DTO `CashflowReportRow` и
  `MoneyAccountOpeningBalance` — по новому обязательному полю (создаются только в `CashReportQuery`).
- Новая cron-задача `app:cash:fx-rates:sync` — `17 */6 * * *`.

## Checks
- `php bin/phpunit` (полный набор) — OK (10527 tests, 61572 assertions) на `8bdf0e9e6`
- после слияния с master: `tests/Unit/Report tests/Unit/Cash tests/Integration/Cash tests/Functional/Finance
  tests/Integration/Shared` — OK (1475 tests, 8507 assertions), включая `SchemaInSyncWithMigrationsTest`
- `php bin/phpunit --testsuite unit` — OK (5324 tests, 30367 assertions), до правок итоговых ревью; после —
  `tests/Unit/Cash tests/Unit/Report` в составе прогонов выше
- php-cs-fixer — 0 из 4938 файлов; после правок ревью по каталогам задачи — 0 из 749; `strict_types` — чисто
- twigcs — No violation found; `lint:twig templates/report` — OK
- PHPStan level 8: каталоги задачи (`src/Report src/Cash src/Finance/Controller` и их тесты) — No errors.
  Полный локальный прогон — 1 ошибка в `tests/Integration/Ingestion/Application/PruneRawRecordsLockingTest.php:535`
  (`missingType.iterableValue`): файл, его зависимости, конфигурация и baseline задачей не менялись, ошибка
  повторяется на чистом кеше; в CI master job «Static analysis» зелёный. Не регресс задачи.
- Мутации по этапам — в `stages/stage-2.md`, `stage-3.md`; на handoff: ссылка сброса без вида — поймана.
- Живой прогон команды против ЦБ (dev-машина, Stage 1) — по 1714 курсов на валюту.
- Скриншоты headless-браузером: вид «в рублях», несошедшийся контроль, откат без курса.

## Reviews
- internal: по итерации на Stage; итоговое ревью в свежей сессии — BLOCKER 0, IMPORTANT 0, MINOR 4, все
  исправлены:
  1. у курса в блоке счетов не было даты — устаревший курс применялся бы незаметно → дата курса на странице;
  2. выбор «по валютам» терялся на периоде без иностранной валюты → скрытое поле и ссылка сброса несут его;
  3. сохранение вида в ссылке сброса не было покрыто тестом → тест, мутация поймана;
  4. HTML-заглушка ЦБ с HTTP 200 давала ERROR → считается недоступностью (WARNING), затянувшуюся ловит
     проверка устаревания курсов.
- external (Codex, `--effort medium`): rounds 3 — Stage 1, Stage 2, handoff. BLOCKER 0, IMPORTANT 4.
  - исправлены (fixed without re-run): запись ЦБ с датой вне диапазона; итог остатков счетов по валютам;
    курс вне `numeric(18,8)`; MINOR — чужой `Record.Id`, два разных курса на одну дату.
  - rejected with reason: «пустая таблица курсов при недоступном ЦБ — WARNING» — оставлен ERROR: сервер без
    доступа к ЦБ иначе молчал бы бессрочно, а отчёт в рублях не строился бы без сигнала.

## Risks, limitations, follow-ups
- Вид по умолчанию «в рублях» — допущение исполнителя: в решении Владельца назван переключатель, умолчание — нет.
- До первого запуска cron после выпуска (до 6 часов) вид «в рублях» откатывается к виду «по валютам» с
  пояснением. Доступность ЦБ с прода не проверялась: если ЦБ недоступен, первый запуск даст ERROR.
- Пока загрузка курсов стоит (до 14 дней до ERROR), отчёт считается по последнему известному курсу; дата
  курса видна в блоке счетов. Считать ли устаревший курс отсутствием курса — решение Владельца (follow-up).
- В блоке счетов «Итого» может отличаться от суммы строк на копейки: строки округлены по счёту, итог — по
  валюте, как сальдо.
- У ноги перевода из нескольких строк разбивки возможен копеечный остаток в контроле переводов; сейчас у ноги
  одна строка (follow-up: остаток — последней строке).
- Унаследовано: сальдо считается из входящих остатков счетов и операций со статьёй; операции без статьи
  дают расхождение в контроле — это показано предупреждением.
- Follow-up: ссылка возврата из сверки с дашбордом открывает вид по умолчанию.

## Owner decision
Ready: PR #3231 "feat(finance): отчёт ДДС в рублях по курсу ЦБ РФ" — добавляет миграцию Version20261213160000:
обратимая, новая пустая таблица fx_rate, существующие данные не затронуты; добавляет cron-задачу
`17 */6 * * *` app:cash:fx-rates:sync. Выполнить release с backup, миграцией и deploy?
Reply: "run the migration and deploy #3231"

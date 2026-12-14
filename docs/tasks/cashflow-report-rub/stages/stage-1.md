### Stage 1: курсы ЦБ в базе и их загрузка — DONE

**Risk:** HIGH-LOCAL
**Stage base commit:** `4929862df46baf9eadde01b46643f6b5a88a1300`
**Work items:** 1.1, 1.2, 1.3, 1.4, 1.5, 1.6

#### What was done
- Таблица `fx_rate` (валюта, дата, рублей за единицу) — обратимая миграция, описание в `CashSchemaExtension`.
- `CbrRateClient` читает `XML_dynamic.asp` ЦБ РФ; `FxRateStore` пишет и читает курсы через DBAL.
- `SyncFxRatesAction` и команда `app:cash:fx-rates:sync`: первый запуск — история с 01.01.2020,
  дальше хвост с последнего сохранённого дня по завтра; cron четыре раза в сутки.
- `CashFacade::getFxRateTable()` и `FxRateTable::rateOn()` — «курс на дату» для Stage 2.

#### Files changed
- `site/migrations/Version20261213160000.php` — new
- `site/src/Cash/Infrastructure/Doctrine/CashSchemaExtension.php` — modified
- `site/src/Cash/Infrastructure/Cbr/CbrRateClient.php` — new
- `site/src/Cash/Infrastructure/Query/FxRateStore.php` — new
- `site/src/Cash/Application/Fx/SyncFxRatesAction.php` — new
- `site/src/Cash/Application/DTO/FxRateTable.php` — new
- `site/src/Cash/Command/SyncFxRatesCommand.php` — new
- `site/src/Cash/Exception/CbrUnavailableException.php`, `CbrContractViolationException.php` — new
- `site/src/Cash/Facade/CashFacade.php` — modified
- `site/config/services.yaml`, `site/config/services_test.yaml` — modified
- `docker/cron/app.cron` — modified
- `ARCHITECTURE.md`, `docs/architecture/changelog.md` — modified
- `site/tests/Unit/Cash/Infrastructure/Cbr/CbrRateClientTest.php`,
  `site/tests/Unit/Cash/Application/DTO/FxRateTableTest.php`,
  `site/tests/Integration/Cash/Fx/FxRatesSyncTest.php`, `site/tests/Support/Cash/CbrXml.php` — new

#### Definition of Done
- [x] таблица `fx_rate` создана обратимой миграцией, описание схемы синхронно с миграциями
- [x] `app:cash:fx-rates:sync` загружает курсы USD, EUR, KZT, повторный запуск не создаёт дублей и запрашивает только хвост
- [x] `CashFacade::getFxRateTable()` отдаёт курсы, «курс на дату» — последний ≤ даты
- [x] cron-строка добавлена, `ARCHITECTURE.md` (Cron-задачи, Cash) и changelog обновлены

#### Checks
- baseline: `php bin/phpunit tests/Unit/Report tests/Functional/Finance tests/Integration/Cash` — OK (870 tests, 6033 assertions)
- targeted: `tests/Unit/Cash/Infrastructure/Cbr`, `FxRateTableTest`, `tests/Integration/Cash/Fx` — OK (24 tests, 104 assertions)
- module: `tests/Unit/Cash tests/Integration/Cash SchemaInSyncWithMigrationsTest` — OK (1144 tests, 4404 assertions), до правок ревью; после них повторён targeted-набор
- PHPStan level 8 по `src/Cash tests/Unit/Cash tests/Integration/Cash tests/Support/Cash` — No errors
- php-cs-fixer (`.php-cs-fixer.php`, без кеша) по `src/Cash`, тестам и миграции — 0 файлов к исправлению
- `supercronic -test docker/cron/app.cron` (0.2.43, sha1 из Dockerfile проекта) — crontab is valid
- живой ЦБ, локальная БД: по 1714 записей на валюту с 01.01.2020, первый запуск 1,1 с, повтор без новых строк, exit 0; `down()` миграции выполнен и возвращён
- тесты написаны до кода; вместо красного прогона (классов ещё не было) — мутации: порог 15 дней, вся история при повторе, пропуск нечитаемого ответа, курс за номинал, отсутствие проверки диапазона и валюты записи — каждая ловится тестом

#### Internal review
- iterations: 1; BLOCKER/IMPORTANT: none; MINOR fixed: тест нечитаемого ответа проходил и без проверки
  (курсов не было — срабатывало устаревание), усилен; запрос идёт по завтрашний день, чтобы курс был в
  таблице к полуночи; `FxRateStore::ratesInForce()` возвращает DTO, а не массив; FOLLOW-UP: нет

#### External review
- required: yes (HIGH-LOCAL Stage, дифф 777 строк в `site/` и `docker/`)
- rounds: 1 (Codex, `--effort medium`); result: fixed without re-run (BLOCKER 0, IMPORTANT 2, MINOR 1)
- confirmed fixed: запись с датой вне запрошенного диапазона отклоняется (дата из будущего остановила бы
  догрузку и скрыла устаревание) — тесты «позже/раньше диапазона»; запись другой валюты (`Record.Id`)
  отклоняется — тест
- rejected with reason: «первый запуск на пустой таблице при недоступном ЦБ должен быть warning и exit 0».
  Оставлен `error`: устаревание отсутствующих курсов иначе проверить нечем, и сервер, с которого ЦБ не
  открывается вовсе, молчал бы вечно, а отчёт в рублях так и не строился бы. Цена — одна ошибка в
  GlitchTip, если ЦБ недоступен именно в момент первого запуска. Контракт уточнён в `ARCHITECTURE.md`
  и в комментарии cron («курсов нет вовсе»), поведение закреплено тестом
  `testNoRatesAtAllIsAFailureEvenWhenCbrIsOnlyUnavailable`
- reviewer limitations: дифф `docker/cron/app.cron` скрипт не берёт — передан текстом в `--context`

#### Risks / reviewer focus
- До первого запуска cron после выкладки таблица пуста: вид «в рублях» (Stage 2) до этого момента
  откатывается к виду «по валютам».
- Формат ответа ЦБ зафиксирован по живым запросам 13–14.12.2026; смена формата даст `error` при первом же запуске.

#### Next
- continue to Stage 2 automatically

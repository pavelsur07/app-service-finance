### Stage 2: расчёт отчёта в рублях — DONE

**Risk:** HIGH-LOCAL
**Stage base commit:** `fc3c10933`
**Work items:** 2.1, 2.2, 2.3, 2.4, 2.5

#### What was done
- `CashflowReportParams::$inRub`; `CashflowReportRequestMapper` включает вид «в рублях» только для
  страницы отчёта (`allowRubView`), по умолчанию; `view=currencies` — вид «по валютам».
- `CashflowRubValuation` — правила пересчёта 2–5 и 7 из `plan.md`; `FxRateMissingException`.
- `CashflowReportBuilder::build()`: при виде «в рублях» и иностранной валюте у компании статьи,
  сальдо и матрица Проект×ЦФО — в `RUB`; payload получил `rubSwitch`, `rub` (курсовая разница,
  остатки счетов на конец, контроль), `rubUnavailable` (откат по правилу 7).
- `CashFacade::listRubValuedTransferLegs()` — иностранные ноги кросс-валютных переводов с рублёвой
  суммой парной ноги; `CashflowReportRow::$transactionId`; `MoneyAccountOpeningBalance::$accountName`.

#### Files changed
- `site/src/Report/Cashflow/CashflowRubValuation.php`, `site/src/Report/Exception/FxRateMissingException.php` — new
- `site/src/Report/Cashflow/CashflowReportBuilder.php`, `CashflowReportParams.php`, `CashflowReportRequestMapper.php` — modified
- `site/src/Cash/Application/DTO/RubValuedTransferLeg.php` — new
- `site/src/Cash/Application/DTO/CashflowReportRow.php`, `MoneyAccountOpeningBalance.php` — modified
- `site/src/Cash/Infrastructure/Query/CashReportQuery.php`, `site/src/Cash/Facade/CashFacade.php` — modified
- `site/src/Finance/Controller/ReportCashflowController.php` — modified (`allowRubView` для страницы)
- `ARCHITECTURE.md`, `docs/architecture/changelog.md` — modified
- `site/tests/Unit/Report/Cashflow/CashflowRubValuationTest.php`, `CashflowReportBuilderRubViewTest.php` — new
- `site/tests/Unit/Report/Cashflow/CashflowReportBuilderTest.php`, `CashflowReportRequestMapperTest.php`,
  `site/tests/Integration/Cash/Facade/CashFacadeCashflowReportReadTest.php` — modified

#### Definition of Done
- [x] вид «в рублях» отдаёт одну валюту `RUB`: статьи, сальдо, курсовая разница, остатки по счетам, контроль; вид «по валютам» прежний
- [x] для каждого периода: сальдо на начало + потоки + курсовая разница = сальдо на конец; конец периода = начало следующего
- [x] пара кросс-валютного перевода даёт ноль; ручная пара — ненулевой остаток в контроле
- [x] нет курса — вид «по валютам» и причина (валюта, дата)

#### Checks
- targeted: `tests/Unit/Report/Cashflow` — OK (44 tests, 276 assertions)
- stage: `tests/Unit/Report tests/Integration/Cash tests/Functional/Finance` — OK (898 tests, 6212 assertions), до правки
  по внешнему ревью; после неё повторён targeted-набор
- PHPStan level 8 по `src/Report src/Cash src/Finance/Controller tests/Unit/Report tests/Integration/Cash/Facade` — No errors
- php-cs-fixer (`.php-cs-fixer.php`, без кеша) по изменённым каталогам — 0 файлов к исправлению
- красный прогон до кода: 22 ошибки (нет классов, метода фасада и параметра); мутации после кода, каждая
  поймана тестом: первый период от начала календарного периода; входящий остаток по курсу первого дня
  периода; потоки курсовой разницы из отфильтрованных строк; счета с нулевым остатком не пропускаются;
  пересчёт рублёвой компании

#### Internal review
- iterations: 1; BLOCKER/IMPORTANT: none
- MINOR fixed: тест не ловил курс первого дня периода вместо дня перед ним (курс в тесте не менялся на
  границе) — добавлен курс на 01.02; курс в блоке счетов отдаётся без хвостовых нулей
- FOLLOW-UP: нет

#### External review
- required: yes (HIGH-LOCAL Stage, дифф 948 строк)
- rounds: 1 (Codex, `--effort medium`); result: fixed without re-run (BLOCKER 0, IMPORTANT 1)
- confirmed fixed: итог остатков счетов складывал эквиваленты, округлённые по счёту, а сальдо округляется
  по валюте — два счёта по 0,05 $ давали ложное расхождение в копейку. Итог считается по валютам, как
  сальдо; регрессионный тест `testAccountsTotalIsRoundedPerCurrencyLikeTheClosingBalance` (красный до правки)
- rejected with reason: нет
- reviewer limitations: шаблоны страницы (Stage 3) в дифф не входили

#### Risks / reviewer focus
- Унаследовано от вида «по валютам» и не менялось: сальдо считается из входящих остатков счетов и операций
  со статьёй; входящий остаток счёта берётся и на дату раньше его открытия — курсовая разница такого счёта
  считается с начала отчёта, а не со дня открытия.
- В блоке счетов «Итого» может отличаться от суммы строк на копейки: строки округлены по счёту, итог — по валюте.
- У ноги перевода из нескольких строк разбивки доли рублёвой суммы округляются по отдельности; сейчас у ноги
  одна строка (`CreateCashTransferAction`).
- Вид по умолчанию «в рублях» — допущение исполнителя (в брифе — «переключатель»), записано в `TASK.md`.

#### Next
- continue to Stage 3 automatically

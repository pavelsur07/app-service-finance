# Stage 4: инварианты и регрессия

Риск: HIGH-LOCAL. Миграций нет.

## Дефект D4 (исправлен)
Очередь делит группы по номеру договора, а черновик правила брал из общих слов только буквы: из группы «договор № 125» получалось условие «поставка договору», которое подходит и договору 1250. Теперь общие слова с цифрами остаются в условии. Правило создаётся отключённым, поэтому данные не страдали. Тест `testDraftKeepsTheCommonContractNumber` красный на старом коде.
Обратная сторона: у черновика из одной операции в условие попадёт и её собственный номер — условие уже, чем нужно; пользователь видит его до включения.

## Матрица инвариантов
Сокращения: Batch — `CashAssignmentBatchApiTest`, Inv — `CashAssignmentInvariantsTest`, Triage — `CashStatementTriageScenarioTest`, Queue — `CashAssignmentQueueApiTest`. Звёздочка — тест добавлен в A.1.

| ID | Реализация | Тест | Результат | Остаточный риск |
|---|---|---|---|---|
| I01 | компания из сессии, `company_id` во всех запросах | Batch `testForeignRowRejectsTheWholeRequestWithoutDetails`, Queue `testGroupKeyBelongsToOneCompany` | PASS | — |
| I02 | `FINANCE_WRITE` на каждом запросе | Batch `testReaderSeesTheQueueButCannotAssign`, браузер* | PASS | — |
| I03 | `CashAssignmentObstacle::LOCKED` при плане, записи и отмене | Batch `testPeriodClosedAfterPreviewStopsConfirmAndUndo`, браузер* | PASS | — |
| I04 | `CashAssignmentWriter` пишет только статью и разбивку | Inv `testAssignUndoAndAssignAgainChangeOnlyTheCategory`* | PASS | — |
| I05 | суммы по валюте и направлению, `bcadd` и целые копейки | Queue `testTotalsUseTheWholeSelectionAndCurrenciesStayApart`, `queue.test.ts` | PASS | — |
| I06 | источник MANUAL, проверка отмены под блокировкой | `testAcceptNeverOverwritesCategoryChosenByHuman`, `CashAssignmentStaleJobsTest`* | PASS после D1 | устаревшее задание пропускается целиком |
| I07 | отпечаток каждой строки, точный состав | Batch `testAnyLaterChangeStopsConfirmAndUndo`*, `testCategoryDirectionChangedAfterPreviewStopsConfirm` | PASS | — |
| I08 | уникальный `confirm_key` | `CashAssignmentRaceTest`*, Batch `testKeyBelongsToOnePlan` | PASS | — |
| I09 | конечная действующая статья; сторно отмечено | Batch `testLimitAndCategoryRules`, `testPlanExcludesUnavailableRowsWithReasons` | PASS | пару проект–ЦФО пакет не меняет |
| I10 | операция с документом исключена, документы не создаются | Inv `testTransferPartsAndDocumentStayOutOfThePackage`*, `testAssignUndo…`* | PASS | — |
| I11 | `audit_log` и `cash_assignment_batch_item` | Inv `testHistoryNamesTheAuthorAndBothValues`* | PASS | запись аудита не содержит номер пакета, связь — через состав пакета |
| I12 | препятствия DELETED, TRANSFER, PARTS | Inv `testTransferPartsAndDocumentStayOutOfThePackage`* | PASS | — |
| I13 | план пишет только свои таблицы | Triage `testStatementIsFullyAssignedAndBalanceStays`, Queue `testReadingDoesNotChangeOperations` | PASS | — |
| I14 | план привязан к компании, `company_id` в ответе очереди | Batch `testCompanySwitchedAfterPreviewStopsConfirm`*, браузер* | PASS | — |

## Контрольная выписка
Triage `testStatementIsFullyAssignedAndBalanceStays` и Queue `testControlStatementSummaryAndGroups`: 10 строк → 9 операций и 1 дубль; без статьи 6 → 4 → 6 → 0; остаток 338 000,00 ₽ на каждом шаге; повторный импорт — 0 движений.

## Группировка
Inv `testDifferentPaymentsOfOneBankAreNotOneGroup`* (комиссия, проценты, основной долг, возврат, свои средства — 5 групп) и `testGroupKeepsPartiesCurrenciesDirectionsAndContractsApart`* (тёзки, валюта, направление, договор, услуга, без контрагента, одинаковые суммы, номер счёта). Строки без контрагента видны вместе, но целиком не выбираются.

## Автоправила
Отключённый черновик, один пакет — одно правило, история без подтверждения не меняется, правило переживает отмену, отмена между проверкой и сохранением — Triage. Изменение правила между просмотром и сохранением — `CashAutoRuleFormApiTest`. Расхождение правила и ИИ — Queue `testRuleSuggestionJoinsTheQueueAndDisagreementNeedsAChoice`.
Отдельного права на автоправила нет: ими управляет тот же `FINANCE_WRITE`, поэтому сценарий «нет прав на автоправила» совпадает с «только чтение».

## Браузер, 1440 и 390 px
`cash-assignment.e2e.cjs` 15/15, `cash-assignment-races.e2e.cjs` 10/10, `cash-assignment-access.e2e.cjs` 14/14 (чтение, закрытый период, конфликт, смена компании в соседней вкладке, старая загрузка).
Загрузка файла через интерфейс в браузере не проходилась: выписка создаётся через `CashFacade`, экран открывается по ссылке из журнала импорта.

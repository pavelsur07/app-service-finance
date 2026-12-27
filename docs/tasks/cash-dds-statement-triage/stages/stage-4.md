### Stage 4: черновик правила и приёмка — DONE

**Risk:** HIGH-LOCAL · **Stage base commit:** `06f55f1a7`

#### Сделано
- `?fromBatch=` в форме автоправила: общие признаки пакета, режим «Отключено», до пяти операций того же контрагента вне статьи.
- Одно правило на назначение (ID правила = ID пакета); после отмены экран ведёт к оставшемуся правилу.
- Конфликт при подтверждении снимает с выбора только спорные строки; пустая вкладка показывает число недоступных.

#### Проверки
- `CashStatementTriageScenarioTest` — сценарий раздела 3: 9 + 1 дубль → 3/6 → 5/4 → отмена → правило → 9/0, остаток 338 000 ₽, повторный импорт 0 движений.
- Functional/Integration/Unit Cash и Architecture: 1814 OK, 10340 assertions. Vitest 627 OK, ESLint, tsc, CS и PHPStan изменённых файлов чистые.
- Нагрузка: `CashAssignmentQueueLoadTest` (10 000 строк), `CashAssignmentConcurrencyTest` (500 строк). Отдельного замера на 1 000 строк нет.
- Браузер, 1440 и 390 px, четыре процесса PHP, сессии в Redis: 15 из 15, пять прогонов подряд.

#### Матрица инвариантов
| ID | Чем подтверждён |
|---|---|
| I01 | `testForeignRowRejectsTheWholeRequestWithoutDetails`, `testAnotherCompanyImportIsNeitherShownNorCounted` |
| I02 | `testReaderSeesTheQueueButCannotAssign` |
| I03 | `testPeriodClosedAfterPreviewStopsConfirmAndUndo`, `testClosedPeriodAndIncompletePartsAreSeparated` |
| I04 | `testPlanConfirmRepeatAndUndo`, сквозной сценарий: 338 000 ₽ |
| I05 | `testTotalsUseTheWholeSelectionAndCurrenciesStayApart` |
| I06 | `testUndoneRowIsNotReassignedByAi` |
| I07 | `testChangedRowRollsBackTheWholeBatch`, `testCategoryDirectionChangedAfterPreviewStopsConfirm`, `CashAssignmentConcurrencyTest` |
| I08 | `testPlanConfirmRepeatAndUndo`, `testKeyBelongsToOnePlan` |
| I09 | `testLimitAndCategoryRules`; сторно (08) — сквозной сценарий |
| I10 | `testDocumentAndRefundLinkAfterAssignmentStopUndo` |
| I11 | таблицы `cash_assignment_batch`, `cash_assignment_batch_item`; `testUndoReturnsTheUnallocatedCategoryWithItsSource` |
| I12 | `testPlanExcludesUnavailableRowsWithReasons` |
| I13 | `testReadingDoesNotChangeOperations`, сквозной сценарий: проверка и сохранение правила не меняют прошлые операции |
| I14 | `testForeignRowRejectsTheWholeRequestWithoutDetails` (план из старой вкладки), браузер: «чужая компания» |

#### Найдено вне задачи (FOLLOW-UP)
- **Гонка сессий при выдаче CSRF-токена.** Сессии в Redis без блокировки. Если первая страница с токеном открыта, пока выполняется фоновый запрос прошлой страницы (воспроизведено на `/api/finance/dashboard/balance-dynamics` сразу после входа), запрос затирает токен: первое изменение отвечает «Неверный CSRF-токен», помогает перезагрузка страницы. Механизм общий для страниц с токеном в сессии. `metadata_update_threshold: 60` не помог (2 падения из 3). Исправление меняет хранение сессий или проверку CSRF всего приложения — отдельная задача. Браузерный сценарий ждёт фоновые запросы, поэтому эту гонку не проверяет.

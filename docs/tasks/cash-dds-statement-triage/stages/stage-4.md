### Stage 4: черновик правила и приёмка — DONE

**Risk:** HIGH-LOCAL · **Stage base commit:** `06f55f1a7`

#### Сделано
- `?fromBatch=` в форме автоправила: общие признаки пакета, режим «Отключено», до пяти операций того же контрагента вне статьи.
- Одно правило на назначение (ID правила = ID пакета); после отмены экран ведёт к оставшемуся правилу.
- Конфликт при подтверждении снимает с выбора только спорные строки; пустая вкладка показывает число недоступных.

#### Проверки
- `CashStatementTriageScenarioTest` — сценарий раздела 3: 9 + 1 дубль → 3/6 → 5/4 → отмена → правило → 9/0, остаток 338 000 ₽, повторный импорт 0 движений.
- Functional/Integration/Unit Cash и Architecture: 1822 OK, 10442 assertions. Vitest 629 OK, ESLint, tsc, CS и PHPStan изменённых файлов чистые.
- Нагрузка: `CashAssignmentQueueLoadTest` (10 000 строк), `CashAssignmentConcurrencyTest` (500 строк). Отдельного замера на 1 000 строк нет.
- Браузер, 1440 и 390 px, четыре процесса PHP, сессии в Redis: 15 из 15, пять прогонов подряд.

#### Ревью на handoff
- Внутреннее (свежая сессия): 0 BLOCKER, 3 IMPORTANT, 7 MINOR. Внешнее, раунд 2 по задаче (Codex): 1 BLOCKER, 5 IMPORTANT. Все подтверждённые исправлены, на серверные дефекты — тесты, красные до исправления.
- Экран: последнее назначение сверяет компанию (`company_id`); раскрытые группы перечитываются после записи.
- Отмена видит перепривязку возврата и вторую оплату сделки: `testRefundMovedToAnotherOriginalStopsUndo`, `testSecondDealPaymentStopsUndo`.
- Правило: повторное создание после удаления, отмена между проверкой и сохранением, чужой `draft_id`, уже созданное правило — `CashStatementTriageScenarioTest`.
- Очередь: закрытые операции отдельно от доступных, операции с документом ОПиУ недоступны, не больше 50 подгрупп контрагента в ответе.
- Журнал импортов: «Уже были», «Пропущено строк», ссылка «Разнести». Кнопка «Разнести» видна и читателю.
- Внешнее, раунд 3 (после BLOCKER): 0 BLOCKER, 3 IMPORTANT, исправлены — fixed without re-run. Отмена не стирает ту же статью, заново назначенную коллегой (`testSameCategoryAssignedAgainByColleagueStopsUndo`); ключ группы зависит от компании (`testGroupKeyBelongsToOneCompany`); пустой отбор и загрузка без связи с операциями не выдаются за «всё разнесено».
- Ревьюер видел только дифф: чтение репозитория в его песочнице не работало.
- Частично отклонено: перенос сводки и групп в SQL. 10 000 разных назначений одного контрагента с правилом — 2,36 с, 50,5 МБ, ответ 25 КБ (`testDifferentPurposesWithRuleStayWithinLimits`); группировка по смыслу назначения живёт в PHP.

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

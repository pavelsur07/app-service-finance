### Stage 1–2: проверка статей ДДС (домен + экран) — DONE

**Risk:** HIGH-LOCAL (миграция, финансовая семантика проверки)
**Stage base commit:** `85636c100`
**Work items:** 1.1–1.4, 2.1–2.3 (план — `../plan.md`)

#### Что сделано
- Phase 0: происхождение статьи уже пишется (`cash_transaction_split.source`, `audit_log` с
  `autoRules`/`aiSuggestion`, `cash_category_suggestion`) — отдельный этап «колонки происхождения»
  не нужен, `cash_transaction` не меняется (кроме индекса `company_id, created_at`).
- Миграции: `Version20261209120000` — `cash_category_review`, `cash_category_review_item`,
  `cash_category_review_setting`; `Version20261209120100` (нетранзакционная) — `CREATE INDEX
  CONCURRENTLY idx_cash_transaction_company_created_at`. Данные не трогают; `down` проверен.
- `CashCategoryReviewQuery`: период, очередь (8 причин), источник статьи, выборка 5 на источник,
  порог существенности (ручной / 1% оборота / топ-10), точность, просрочка.
- Actions: вердикт («Верно» / «Исправить» через `UpdateCashTransactionAction`), закрытие (ключ
  повтора, сверка периода), ручной порог.
- Экран «Операции ДДС» → «Проверка», пункт меню «Проверка статей ДДС», баннер на списке операций.

#### Чек-лист приёмки (plan.md §4)
- [x] Миграция: 3 таблицы, `SchemaInSyncWithMigrationsTest` зелёный, down/up работает.
- [x] Каждая причина очереди — тест `testQueueReasons` (+ отклонённая подсказка ИИ — не причина).
- [x] Источник статьи — `testSourceOfCategory`.
- [x] Выборка 5 на источник, стабильна, исправление не меняет корзину — `testSample…`, `testCorrectedSampleRow…`.
- [x] Порог: авто 12 000 из 3 456 789, ручной, топ-10 — `testMateriality…`, `testTopTen…`.
- [x] «Верно» повторно — одна строка — `testConfirmIsIdempotent…`.
- [x] «Исправить» через Update-путь, было → стало; закрытый период — отказ — `testCorrect…`, `testLockedPeriod…`.
- [x] Вердикт устаревает при смене статьи — `testCorrectChangesCategoryAndVerdictGoesStale…`.
- [x] Закрытие: не закрывается с нерешённым, повтор ключа, сдвиг периода, конкурентное закрытие — `testClose…`, `CloseCashCategoryReviewConcurrencyTest`.
- [x] Чужая компания → 404 — функциональный тест.
- [x] Права FINANCE_READ / FINANCE_WRITE + CSRF.
- [x] Баннер — `testOperationsListRemindsAboutReview`.
- [x] Гейты: PHPStan (Cash + тесты), cs-check, strict-types, twigcs, lint:twig, unit 5271, integration+functional 5061.

#### Ревью
- Внутреннее (свежая сессия): 1 BLOCKER, 3 IMPORTANT, 6 MINOR — исправлены BLOCKER, IMPORTANT, MINOR 5–8, 10; MINOR 9 и FOLLOW-UP — ниже.
- Внешнее (Codex), раунд 1: 2 BLOCKER, 3 IMPORTANT — все исправлены с тестами:
  lost update при исправлении (блокировка операции до DTO + `seenCategoryId`), поздний commit импорта
  (конец периода −1 час, `ponytail`: транзакция длиннее часа — нужна общая блокировка), устаревание
  вердикта мультиразбивки по истории, места решённых строк выборки, индекс `CONCURRENTLY`.
- Внешнее (Codex), раунд 2: BLOCKER нет, 5 IMPORTANT — исправлены с тестами: версия статьи
  (статья + время истории, `decided_at` с микросекундами) вместо id статьи; сервер ограничивает
  конец периода отставанием; проверенные без смены статьи отсекаются до топа и выборки; НДС при
  исправлении сохраняется; «принято ИИ» — пока статью не назначали после принятия (`ponytail`:
  окно в минуту между решением и записью истории). Раунд 3 не нужен: BLOCKER в раунде 2 нет.

#### FOLLOW-UP
- `CashTransactionsChanged` из вложенного `UpdateCashTransactionAction` уходит до commit внешней транзакции.
- Правка других полей у операции с разбивкой `auto`/`import` пишет аудит `splits` → ложное «изменено после проверки».
- Страница без пагинации: при сотнях строк очереди тяжёлый HTML (select статей в каждой строке).
- Слепая перепроверка ИИ, уведомления, запрет самопроверки, порог для валют кроме RUB.

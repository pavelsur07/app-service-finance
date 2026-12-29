### Stage 1: API карточки, создания и правки — DONE

**Risk:** HIGH-LOCAL
**Stage base commit:** `b81200366`
**Work items:** 1.1–1.5

#### What was done
- `GET /api/cash/transactions/form`, `GET|PUT /api/cash/transactions/{id}`, `POST /api/cash/transactions`.
- Проверки — та же `CashTransactionType`; пропущенное поле запроса — 422, а не очистка значения.
- Создание по ключу повтора: те же данные — та же операция, другие — 409 `cash_transaction_already_saved`.
- Отпечаток ввода вынесен из `AddPartnerTransactionAction` в `CashTransactionEntryFingerprint`; ответы кабинета партнёра прежние.
- Правило «создать документ» общее для списка и карточки (`CashTransactionPage::createFrom`).

#### Files changed
- `site/src/Cash/Controller/Api/Transaction/CashTransaction{Form,Card,Create,Update}ApiController.php` — new
- `site/src/Cash/Api/Request/CashTransactionFormRequest.php`, `Api/Response/CashTransaction{Form,Card}Response.php` — new
- `site/src/Cash/Application/CreateCashTransactionByKeyAction.php`, `Application/Service/Transaction/CashTransactionEntryFingerprint.php` — new
- `site/src/Cash/Http/CashTransactionForm.php`, `Infrastructure/Query/CashTransactionCardQuery.php`, `Exception/CashTransactionAlreadySavedException.php` — new
- `AddPartnerTransactionAction`, `PartnerTransactionAlreadySavedException`, `CashTransactionPage`, `CashTransactionListQuery`, `CashAutoRulePage` (docblock) — modified
- `site/assets/api/schema.d.ts`, `ARCHITECTURE.md`, `docs/architecture/changelog.md` — modified

#### Definition of Done
- [x] чтение, создание, правка; права, чужая компания, закрытый период, перевод, мультиразбивка
- [x] повтор и конкурентный повтор; число запросов карточки не зависит от числа документов
- [x] OpenAPI и `schema.d.ts`

#### Checks
- baseline: 141 тест страниц операции — OK
- красные до кода: 26 из 26 тестов карточки
- module: `tests/{Functional,Integration,Unit}/Cash tests/Architecture` — OK, 1902 теста (до правки по ревью); после неё `CashTransactionCardApiTest` — OK, 27 тестов
- PHPStan level 8 и CS по изменённым файлам — чисто (до правки по ревью)
- `make site-stan` целиком упал на лимите памяти 2 ГБ при записи кэша результата, ошибок кода не показал; повторить на handoff

#### Internal review
- iterations: 1; BLOCKER/IMPORTANT: none; FOLLOW-UP: одновременная правка операции двумя людьми

#### External review
- required: yes (HIGH-LOCAL, дифф > 500 строк)
- rounds: 1 (Codex); result: fixed without re-run
- confirmed fixed: IMPORTANT — неполный PUT молча снимал статью, контрагента и описание (регрессионный тест был красным); MINOR — `nullable` обязательных полей
- rejected with reason: `idempotency_key` в типах обязателен и для PUT — так openapi-typescript выводит поля со значением по умолчанию во всей схеме; сервер его при PUT не требует
- reviewer limitations: только дифф, чтение репозитория заблокировано песочницей

#### Next
- continue to Stage 2 automatically

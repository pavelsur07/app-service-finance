### Stage 2: API разбивки, возвратов и документа — DONE

**Risk:** HIGH-LOCAL
**Stage base commit:** `f28fc9287`
**Work items:** 2.1–2.6

#### What was done
- `PUT /{id}/splits`, `GET|POST /{id}/refunds`, `DELETE /{id}/refunds/{originalId}`, `GET|POST /{id}/refund-pl` в `/api/cash/transactions`.
- `create-from` возвращает `document_id`; остальное в его ответе прежнее.
- Данные меняют прежние Action без правок: блокировки и версии те же.
- Отличие от плана: `GET /{id}/splits` не нужен — строки отдаёт карточка, статьи — варианты формы.

#### Files changed
- `site/src/Cash/Controller/Api/Transaction/`: `CashTransactionSplits`, `CashTransactionRefunds`, `CashTransactionRefundLink`, `CashTransactionRefundUnlink`, `CashRefundPl`, `CashRefundPlDecide` (`*ApiController.php`) — new; `CashTransactionCreateFromApiController.php` — modified
- `site/src/Cash/Api/Request/{CashTransactionRefundLink,CashRefundPlDecision}Request.php`, `Api/Response/{CashTransactionRefunds,CashRefundPl}Response.php` — new
- `site/src/Cash/Application/DTO/CashTransactionSplitInput.php` — ключ `cashflow_category_id`
- `site/tests/Functional/Cash/Api/CashTransactionRefundApiTest.php` — new; три теста Cash — modified
- `site/assets/api/schema.d.ts`, `ARCHITECTURE.md`, `docs/architecture/changelog.md`

#### Definition of Done
- [x] права, изоляция, устаревшая версия, закрытый период, защищённая связь, повтор решения
- [x] документ по операции сделки и по зарплате — прежние `DealCardApiTest`, `PayrollTest`
- [x] OpenAPI и `schema.d.ts`

#### Checks
- красные до кода: 8 из 9 новых и изменённых тестов
- module: Cash, Architecture, `DealCardApiTest`, Payroll — OK, 2057 тестов
- PHPStan level 8 и CS изменённых файлов, `api:types:check` — чисто

#### Internal review
- iterations: 1; MINOR fixed: лишний перехват чужого справочника в `create-from` (его раньше проверяет `FinanceFacade`)

#### External review
- required: yes (HIGH-LOCAL, дифф > 500 строк)
- rounds: 1 (Codex); result: BLOCKER нет, единственный IMPORTANT отклонён
- rejected with reason: «UUID в верхнем регистре в адресе меняет сторону пары в `GET /refunds`» — недостижимо: `Requirement::UUID` принимает
  только строчные буквы, такой адрес получает 404 в маршруте (проверено запросом)
- reviewer limitations: только дифф, чтение репозитория заблокировано песочницей

#### Next
- continue to Stage 3 automatically

### Stage 3: API документа — DONE

**Risk:** HIGH-LOCAL
**Stage base commit:** коммит Stage 2
**Work items:** 3.1–3.3

#### What was done
- `/api/balance/documents`: создание, правка, проведение, удаление, сторно; `SaveBalanceDocumentAction` вызывает `saveDraft` или `saveAndPost`.
- `BalanceLedgerService` не менялся.

#### Checks
- `BalanceDocumentsApiTest` и `ModuleWriteGateCoverageTest` — 17 тестов, 276 проверок, зелёные
- PHPStan `src/Balance` и тестов — без ошибок; CS — чисто; `schema.d.ts` перегенерирован

#### Internal review
- BLOCKER/IMPORTANT: нет. Права `prepare` и `post` проверены по отдельности, чужой документ и счёт — 404, повторы не создают второй документ.

#### External review
- раунд на handoff: дифф меньше 500 строк без тестов и сгенерированных типов

#### Next
- Stage 4

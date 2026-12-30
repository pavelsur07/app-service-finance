### Stage 1: API документа — DONE

**Risk:** HIGH-LOCAL
**Stage base commit:** `61ae15430`
**Work items:** 1.1–1.5

#### What was done
- `GET /api/finance/documents/form`, `GET …/{id}`, `GET …/{id}/copy`, `POST …`, `PUT …/{id}`; CSRF и формат ошибок — `DocumentJournalApiSubscriber`.
- Проверки — прежняя `DocumentType`; операции правки связаны по id, ошибки — по номеру строки запроса.
- Повтор с другими данными и устаревшая версия — 409. Под блокировкой теперь сверяются и номер, описание, контрагент, описания операций.

#### Checks
- `DocumentCardApiTest` и `ManualDocumentActionsTest` — 45 тестов, 233 проверки; `tests/{Functional,Integration,Unit}/Finance`, `tests/Architecture` — 744 теста, красный был только новый тест с неверной фикстурой, исправлен.
- PHPStan level 8 и CS изменённых файлов — чисто, baseline не рос.

#### Review
- Внутреннее: BLOCKER 0, IMPORTANT 0.
- Внешнее (Codex, medium), раунд 1: BLOCKER 0, IMPORTANT 3 — исправлены без повторного запуска: пустой ключ повтора давал 500; описание и номер терялись при одновременной правке; запрос на каждый ЦФО.

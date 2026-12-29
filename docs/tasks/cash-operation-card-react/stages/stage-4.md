### Stage 4: просмотр, разбивка, возврат в ОПиУ и чистка — DONE

**Risk:** MEDIUM
**Stage base commit:** `51f034a71`
**Work items:** 4.1–4.5

#### What was done
- На остров `cash-operation-pages` перенесены `show`, `splits`, `refund-pl`; их маршруты — GET-оболочки.
- «Создать документ ОПиУ» в карточке работает как в списке: только `create-from`.
- Удалены HTML POST удаления, восстановления, связи возврата и документа ОПиУ, `CreatePnlDocumentFromTransactionAction`,
  формы разбивки, пять шаблонов и `transaction_splits.js`.
- При смене направления неподходящая статья сбрасывается с пояснением.
- По снимкам исправлены: разбивка на 390 px, отступы карточек «Возвраты» и «Взаиморасчёты».

#### Tests
- HTML-сценарии карточки, разбивки и возвратов переведены на API и оболочки; изоляция компаний — GET `splits` и `refund-pl`.
- e2e `dds-operation-new` и `dds-operation-page` переписаны под остров.

#### Checks
- typecheck, lint, build — чисто; vitest — 700 тестов
- phpunit Unit, Integration, Functional Cash, Architecture, Settlement, Payroll — 1928 тестов, 1 падение
  (`McpCashDraftPageTest`, старая вёрстка карточки); исправлено, тест перепроверен отдельно
- e2e на локальном стенде: создание 14/14, правка, просмотр и разбивка 22/22
- вручную на стенде: связь возврата, решение и его отмена, документ ОПиУ с подтверждением

#### External review
- required: no (MEDIUM); раунд на handoff

#### Next
- Handoff

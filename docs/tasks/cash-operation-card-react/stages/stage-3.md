### Stage 3: создание и правка на React — DONE

**Risk:** MEDIUM
**Stage base commit:** `2bda66d01`
**Work items:** 3.1–3.5

#### What was done
- Остров `cash-operation-pages` (`data-page`: `new`, `edit`), код — `modules/cash/features/operation`.
- Поля статьи, контрагента и проекта вынесены в `shared/filters/PickerFields.tsx`; автоправила используют их же.
- `cash_transaction_new` и `cash_transaction_edit` — GET-оболочки, HTML POST убран. Перевод по-прежнему уходит на просмотр.
- Сообщение после сохранения показывает список (`shared/lib/nextNotice.ts`), фильтры списка сохраняются.
- Удалены Twig-страницы создания и правки и `dds_operation.js`.

#### Tests
- vitest: сумма, изменения формы, проверка, ошибки сохранения.
- Новый `CashOperationPageShellTest`: пропсы, право чтения, чужая операция, неверный UUID, POST — 405, перевод.
- Сценарии HTML-форм перенесены на API: `CashTransactionResponsibilityCenterApiTest`, `SettlementExistingSourceUiTest`,
  `CashTransactionCategoryTreeTest`; остальные уже были в `CashTransactionCardApiTest`. Партнёрский повтор — `PartnerCashIdempotencyTest`.

#### Checks
- lint, typecheck, build — чисто; vitest — 691 тест
- phpunit `Functional/Cash`, `Functional/Settlement`, `Architecture` — OK, 518 тестов, 5957 проверок
- PHPStan и CS изменённых файлов, cs-twig — чисто; baseline PHPStan меньше на 3 записи

#### Internal review
- iterations: 1

#### External review
- required: no (MEDIUM)

#### Next
- continue to Stage 4 automatically

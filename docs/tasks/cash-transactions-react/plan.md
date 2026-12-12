# cash-transactions-react: «Операции ДДС» без перезагрузок

Страница `/finance/cash-transactions/` переходит с Twig + ванильного JS на React-остров
внутри текущего макета (Tabler, классы `.vf-ops-*`). Цель — фильтры, пагинация и
действия со строками без перезагрузки страницы.

Решения Владельца (12.12.2026):

1. React-остров внутри текущей страницы, не `apps/account`.
2. Twig отдаёт рамку (layout, меню, баннер проверки статей); шапка, вкладки, фильтры,
   таблица и пагинация — в острове.
3. Состояние — в адресе, имена параметров прежние (`dateFrom`, `accountId`…):
   ссылки, экспорт, «Назад», возврат после редактирования продолжают работать.
4. CSS — текущие классы страницы (`.vf-ops-*`, Tabler), не кит нового слоя.
5. Бизнес-логика (статус ОПиУ, доступность «Создать на основании», знак суммы) — на
   сервере; в JSON готовые значения.
6. Окна, меню и выпадающие списки — состояние React, не JS Bootstrap.

Правила контроллеров — в ответе Владельцу (12.12.2026): страница и API — разные
контроллеры; вход — Request DTO (`MapQueryString` / `MapRequestPayload`); выход —
Response DTO (snake_case); ошибки — исключения → `CashExceptionListener` →
`{error:{code,message,fields?}}`; CSRF — один токен `cash_api` в `X-CSRF-Token`,
проверка в одном listener; права — `IsGranted(ModuleAccess::FINANCE_*)`, чужое — 404.

Baseline (12.12.2026, worktree от `origin/master` 17acbe1cd):
`phpunit tests/Functional/Cash/Controller --filter 'CashTransaction|Suggestion|CashCompanyIsolation|CreateFrom|BulkDelete|AutoRuleMatch'`
— OK, 166 тестов, 1092 проверки.

## Stage 1: API чтения списка
Risk: HIGH-LOCAL (новый эндпоинт)
Definition of Done:
- `GET /api/cash/transactions` отдаёт страницу операций с теми же фильтрами, что HTML-страница
  и экспорт (включая переход из отчёта ДДС: `includeChildren`, `projectIds`, `centerIds`).
- Вход — `CashTransactionListRequest` с проверками; неверный ввод — 422 `validation_failed` с `fields`.
- Строка несёт готовые `pnl_status`, `create_from`, `ai_suggestion`, `ai_auto_applied_confidence`, `transfer_id`.
- Число SQL-запросов не зависит от числа строк на странице.
- `/api/cash/*`: HttpException и ошибки проверки → `{error:{code,message}}`; CSRF для
  изменяющих методов — один listener.
- Тесты: фильтры, изоляция компаний, 422, пагинация, N+1, формат ошибок, CSRF.
- Исключено: изменения HTML-страницы, фронт.

## Stage 2: JSON-действия
Risk: HIGH-LOCAL
Definition of Done:
- `DELETE /api/cash/transactions/{id}`, `POST /api/cash/transactions/bulk-delete`,
  `POST /api/cash/ai-suggestions/{id}/accept|dismiss`, `GET|POST /api/cash/transactions/{id}/auto-rule`,
  `POST /api/cash/transactions/{id}/create-from`.
- Ответы: строка `{item}` после изменения, 204 после удаления, `{deleted}` для пачки.
- Тесты: успех, отказ (закрытый период, перевод, чужая компания), повтор.
- Старые HTML-маршруты живут до Stage 4.

## Stage 3: React-остров
Risk: MEDIUM
Definition of Done:
- `modules/cash/features/transactions-list/` (Widget + View) и общие компоненты в `shared/`:
  `Amount`, `pluralRu`, `useUrlQueryState`, `Pagination` (из `_legacy`), `Popover`, `FilterPill`,
  `ListPicker`, `EntityPicker`, `AppliedFilters`, `Modal`, `DropdownMenu`, `useRowSelection`.
- vitest на чистую логику; `npm run lint`, `build`, `test:unit`, `api:types:check`.

## Stage 4: Переключение
Risk: MEDIUM
Definition of Done:
- `index.html.twig` — рамка с островом; удалены `_filters`, `_table`, `_row`, `_ai_suggestion`,
  `_bulk_delete_modal`, `_create_from_modal`, `_auto_rule_modal`, `assets/pages/cash_transactions.js`,
  неиспользуемые HTML-маршруты действий. `_filter_bar` и `_delete_modal` остаются (нужны
  «Документам ОПиУ» и странице операции).
- e2e и функциональные тесты списка переведены на API; `ARCHITECTURE.md`; скриншоты стенда.

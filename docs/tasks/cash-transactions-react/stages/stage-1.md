# Stage 1: API чтения списка операций ДДС

## Какую задачу решаем

Остров не может получить список без перезагрузки: данные есть только в Twig. Нужен
JSON-эндпоинт с теми же фильтрами, готовыми значениями для строки (статус ОПиУ,
«Создать на основании», подсказки ИИ) и единым форматом ошибок для `/api/cash/*`.

## Что будет результатом

- `GET /api/cash/transactions` → `{items, total, page, limit}`.
- `src/Cash/Api/Request/CashTransactionListRequest.php` — вход: 13 фильтров + `page`, `limit` (1–200, по умолчанию 20).
  Нормализация — через существующий `CashTransactionFilters::fromQuery`, поэтому выборка совпадает с HTML-страницей.
- `src/Cash/Api/Response/CashTransactionRowResponse.php`, `CashTransactionListResponse.php` — выход, snake_case, схема OpenAPI.
- `src/Cash/Infrastructure/Query/CashTransactionListQuery.php` — страница + пакетная догрузка (разбивки,
  документы с операциями, переводы, подсказки ИИ, автоприменение); логика статусов — перенос из `_row.html.twig` без изменений.
- `paginateByCompanyWithFilters` подтягивает счёт, контрагента и проект fetch-join'ом (HTML-страница тоже выигрывает).
- `CashExceptionListener`: на `/api/cash/*` — ошибки проверки (422, `fields`), `HttpException`, `\DomainException` (422,
  сообщение уже пользовательское: те же тексты HTML-страница показывает во flash) → `{error:{code,message}}`.
- `CashApiCsrfListener` перенесён в Stage 2: в Stage 1 изменяющих маршрутов `/api/cash/*` нет — проверять нечем.

Не входит: экспорт остаётся на `CashTransactionFilters` (остров строит ссылку из того же адреса — переделка не нужна).

## Что считаем выполненной работой

Тесты написаны первыми и зелёные; HTML-страница и её тесты не изменились; PHPStan по `src/Cash` и
`tests/Functional/Cash` без новых ошибок; CS чисто.

## Чек-лист приёмки

- [x] Каждый фильтр (`dateFrom/To`, `accountId`, `categoryId`+`includeChildren`, `counterpartyId`, `direction`, `currency`,
      `amountMin/Max`, `q`, `projectIds`, `centerIds`) сужает выдачу так же, как HTML.
- [x] Операции чужой компании не попадают в выдачу ни при каком фильтре.
- [x] `limit=201`, `currency=BTC`, `dateFrom=вчера`, `accountId=не-uuid`, `projectIds=мусор` → 422 `validation_failed` с `fields`.
- [x] `page=2` отдаёт остаток; `total` — число по фильтру.
- [x] Строка: сумма строкой, валюта, направление, счёт, статьи, проект, контрагент (displayName ?? name), описание,
      `transfer_id`, `pnl_status` (violated/done/available/unavailable), `create_from` (null у перевода), `ai_suggestion`,
      `ai_auto_applied_confidence`.
- [x] Число SQL-запросов на 2 и на 12 строках одинаковое.
- [x] Без входа — не 200; без прав модуля — 403 JSON.
- [x] Схема OpenAPI и `schema.d.ts` обновлены.

## Итог

DONE 12.12.2026.

- Тесты: `tests/Functional/Cash/Api/CashTransactionListApiTest.php` (14, красные до реализации),
  `CashExceptionListenerTest` (+8 сценариев). Тест N+1 проверен на поломку: без `warmDocuments()` 13→33 запроса,
  без fetch-join контрагента/проекта 14→34.
- Регрессия HTML-страницы: тот же набор, что baseline, — OK, 166 тестов.
- PHPStan `src/Cash tests/Functional/Cash/Api tests/Unit/Cash/Infrastructure` — No errors; CS — чисто после fix.
- `schema.d.ts`: +175 строк, только `/api/cash/transactions` и две схемы.
- Отклонение от плана: `CashApiCsrfListener` → Stage 2 (нет изменяющих маршрутов). Экспорт остаётся на
  `CashTransactionFilters` — остров строит ссылку из того же адреса.
- Внутреннее ревью: IDOR — выборка, догрузка по id уже отфильтрованной страницы, переводы и подсказки — все с
  `companyId`; доступ — `ROLE_USER` + `FINANCE_READ`; ошибки, не относящиеся к Cash API, не перехватываются
  (500 логирует Symfony). BLOCKER/IMPORTANT: 0.

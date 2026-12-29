# cash-operations-pages-react: «История», «Удалённые» и «Авто-правило применено» на React

Вкладки раздела «Операции ДДС» `/cash/transactions/audit`, `/finance/cash-transactions/deleted` и
`/finance/cash-transactions/auto-rule-apply` переходят с Twig на React по образцу
`docs/tasks/cash-transactions-react`: Twig отдаёт оболочку, остров читает `/api/cash/*`.

Правила переноса (решения Владельца из `cash-transactions-react/plan.md`):
- адреса, параметры (`page`, `run`, `edit`) и имена маршрутов страниц прежние;
- состояние — в адресе, действия без перезагрузки; классы `.vf-ops-*` и Tabler;
- права и видимость прежние: чтение — `FINANCE_READ`, запись — `FINANCE_WRITE`, чужое — 404;
- смысл пересчёта автоправил (предпросмотр → подтверждение автором → очередь) не меняется.

Осознанные отличия от Twig:
- «История»: действие и поля по-русски, автор — e-mail вместо UUID (`CompanyFacade::userEmails`), операция — ссылка
  (в Twig условие `/^\\d+$/` на UUID не срабатывало никогда). Полный `diff` остаётся под «Подробности».
- «Удалённые»: «Восстановить» видна только с правом записи (раньше кнопка была у всех, а POST отвечал 403).

Baseline (29.12.2026, 58d23cb91): phpunit по страницам, API и гейтам Cash — OK, 98 тестов, 945 проверок;
`npm run typecheck`, `npm run lint` — чисто, vitest — 657 тестов.

## Stage 1: JSON API
Risk: HIGH-LOCAL (новые эндпоинты)
stage_base_commit: 58d23cb91342d5a15414f11948151792a6f9f591
Definition of Done:
- `GET /api/cash/transactions/audit`, `GET /api/cash/transactions/deleted` — страницы по 50.
- `GET|POST /api/cash/auto-rule-runs`, `GET /api/cash/auto-rule-runs/{id}`, `POST …/{id}/confirm`.
- Восстановление — существующий `POST /api/cash/transactions/restore`.
- Тесты: изоляция компаний, права, 422, чужой неподтверждённый предпросмотр — 404, повтор подтверждения,
  сбой очереди — 503 и запуск не подтверждён, N+1 у «Удалённых».
Work items: 1.1 тесты; 1.2 журнал и удалённые; 1.3 запуски; 1.4 схема TS.
Stage checks: phpunit модуля Cash, phpstan и cs изменённых файлов, `api:types`.
Reviewer focus: IDOR, доступ к чужому предпросмотру, повтор подтверждения.

## Stage 2: React-остров и переключение страниц
Risk: MEDIUM
Definition of Done:
- Один Vite entry `cash_operations_pages`, страница — `data-page` (как `cash-auto-rules`).
- Загрузка, пустота, ошибка, пагинация, страница за концом списка, «Назад».
- Удалены Twig-страницы и HTML POST `cash_transaction_auto_rule_run_preview`, `…_apply_enqueue`.
  `cash_transaction_restore` остаётся: его использует карточка операции.
- vitest на чистую логику, функциональные тесты оболочек, smoke в браузере, `ARCHITECTURE.md`, changelog.
Work items: 2.1 общая шапка и вкладки; 2.2 история; 2.3 удалённые; 2.4 запуски; 2.5 оболочки и чистка; 2.6 документы.
Stage checks: lint, typecheck, test:unit, build, cs-twig, phpunit Cash.
Reviewer focus: потерянные при переносе тексты и состояния, двойная отправка.

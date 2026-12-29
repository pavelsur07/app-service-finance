# cash-operations-pages-react — handoff

**Branch:** `feat/cash-operations-pages-react` · база `58d23cb91` · миграций нет

## Результат
- `/cash/transactions/audit`, `/finance/cash-transactions/deleted`, `/finance/cash-transactions/auto-rule-apply` — React-остров
  `cash-operations-pages`, адреса прежние. Данные — шесть маршрутов `/api/cash/*` (`ARCHITECTURE.md`, «Cash: страница «Операции ДДС» и JSON API»).
- Удалены пять Twig-шаблонов и два HTML POST-контроллера предпросмотра и подтверждения.

## Проверки
- `phpunit`, полный набор: 11512 тестов, 1 падение — `ConcurrentPostTest` (Payroll): тест поднимает ядро с `debug=false` и взял
  контейнер из локального кеша от 26.12, старше правки конструктора от 27.12. После `cache:clear` тест отдельно зелёный; полный набор не повторялся.
- PHPStan level 8 — без ошибок; baseline сокращён (`phpunit.assertCount` в `CashTransferControllerTest`: 5 → 3).
- CS: 0 нарушений по репозиторию (первый прогон CI нашёл одно в `CashAutoRuleRunResponse`, исправлено). strict_types, twigcs, lint:twig — чисто.
- Фронт: typecheck, lint, build — чисто; vitest — 670 тестов; `schema.d.ts` совпадает с OpenAPI.
- Smoke в Chromium на отдельной локальной базе: сценарии Stage 2, отказ при повторном восстановлении, недоступное правило в прежней выборке.

## Ревью
- Внутреннее (свежая сессия): BLOCKER 0, IMPORTANT 1, MINOR 5 — исправлены.
- Внешнее (Codex, 1 раунд): BLOCKER 0, IMPORTANT 2, MINOR 1 — исправлены, fixed without re-run. Ограничение: ревьюер видел только дифф.

## Follow-up
- `cash_auto_rule_run.confirmed_at` — TIMESTAMP без зоны: при сессии БД не в Europe/Moscow время могло бы сместиться. Было до задачи, не проверялось.

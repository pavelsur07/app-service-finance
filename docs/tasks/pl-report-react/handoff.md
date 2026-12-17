# pl-report-react — handoff

**Branch:** `feat/pl-report-react`

## Summary of stages
- Stage 1 — один разбор параметров и `GET /api/finance/pl-report`; JSON и XLSX на тех же классах.
- Stage 2 — React-остров вместо Twig-страницы; вид, цифры и адреса прежние, перезагрузок нет.

## Migrations
Нет.

## Public API / contract changes
- Новый `GET /api/finance/pl-report` (`FINANCE_READ`). Адрес страницы, имена параметров, JSON и XLSX прежние.

## Checks (17.12.2026)
- phpunit: `unit` (5405) и `integration` (3502) — без падений в общем прогоне; он остановился на 90% по лимиту памяти PHP 1 ГБ
  внутри `functional`, поэтому `functional` прогнан отдельно с лимитом 2500M — OK (1822 tests, 15355 assertions).
- PHPStan level 8, весь проект — No errors; после правок по ревью — `src/Finance`, тесты Finance и Company — No errors.
- php-cs-fixer, strict_types — 0 из 5013; twigcs, `lint:twig` — чисто.
- eslint, `vite build`, vitest 275 — зелёные. `schema.d.ts` перегенерирована из OpenAPI.
- Сверка старой и новой страницы на 17 адресах — `stages/stage-2.md`. JSON-выгрузка совпала, кроме `meta.generated_at`;
  XLSX сверен по статусу, заголовкам и размеру, содержимое — тестами.

## Reviews
- internal (свежая сессия): BLOCKER 0, IMPORTANT 0, MINOR 7. Исправлены: справочники фильтров с каждым ответом, сброс чужого
  отбора при смене компании, раскрытые статьи после ошибки, тест 403, документация, «Назад».
  - rejected: снимать блокировку панели при ошибке после «Назад» — клик построил бы запрос из фильтров другого адреса;
    выход — «Повторить». Применять месяц по `blur` — прежнее поведение то же.
- external: Codex, 1 раунд: BLOCKER 0, IMPORTANT 2, MINOR 1 — исправлены, fixed without re-run (выгрузка с датами экрана,
  «Назад» при медленном ответе, годы до 2000-го).

## Risks, limitations, follow-ups
- Без JS страница пустая (раньше отчёт рисовал сервер).
- Тестов компонентов в проекте нет: вёрстка и клики проверены на стенде.
- `POST /finance/report/preview/recalc` не имеет кнопки в интерфейсе и раньше её не имел — не трогали.
- Follow-up: недостижимая проверка `supportsProjectDimension()` в `PlReportProjectsCompareBuilder`.

## После деплоя
1. Открыть отчёт у реальной компании: цифры, фильтр, «Назад», XLSX.
2. GlitchTip: нет новых ошибок `/api/finance/pl-report` и JS-ошибок страницы.

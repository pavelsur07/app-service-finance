# React-журнал документов ОПиУ — handoff

**Ветка:** `feat/finance-documents-react` · **PR:** [#3254](https://github.com/pavelsur07/app-service-finance/pull/3254) · **Base:** `master` (`302747ecd`)

## Результат

- `/documents/`, `/documents/operations`, `/documents/deleted` — общий React-остров. Фильтры и пагинация без перезагрузки, URL и восстановление состояния, раскрытие операций, адаптивная таблица, закреплённая шапка, меню и модалки.
- JSON API на существующих репозиториях и финансовых сервисах; типизированные DTO/OpenAPI. Company scope, FINANCE_READ/WRITE, CSRF, безопасные повторные мутации.
- Redis-состояние журнала атомарно упорядочено по началу запроса, привязано к сессии, пользователю и компании. Формы и выгрузка доступны по существующим маршрутам.
- Переход из отчёта ОПиУ проверен после синхронизации с master (равенство значений отчёта и результата JSON-журнала по параметрам исходной ссылки).
- Миграций и новых зависимостей нет.

## Коммиты

- `8350f1ce4` API журнала.
- `bc0627cb4` React и перенос тестов.
- `b0295f5ae` повторная инвалидация кеша после идемпотентной мутации.
- `5072ab27c` синхронизация с master, разрешение конфликта changelog.
- `d7fc16eff` адаптация интеграционного сценария перехода из отчёта к React-журналу. CI этого коммита — 22 success, 5 skipped по условиям workflow, PR mergeable CLEAN.

## Проверки

| Проверка | Результат |
|---|---|
| `composer test:unit` | 5405 тестов, 30564 assertions |
| `composer test:integration` | 3503 теста, 16748 assertions |
| `composer test:functional` | 1838 тестов, 15745 assertions |
| `composer cs:check` / `composer cs:strict-types` | 5035 файлов, 0 исправлений |
| PHPStan level 8 | Полный 4997 файлов, OK на `b0295f5ae` до синхронизации с master; после неё focused PHPStan затронутого upstream отчёта и теста — OK, полный CI на `d7fc16eff` — SUCCESS |
| `lint:twig templates`, Twig CS | 452 файла, OK |
| `npm run lint`, `npm run build`, `npm run test:unit`, `npm run api:types:check` | OK, 282 unit-теста / 25 файлов после синхронизации |
| Puppeteer `tests/e2e/documents-journal.e2e.cjs` | 8 сценариев на собранном острове с локальным HTTP fixture, повторены после синхронизации; API проверен функциональными тестами |

Полная локальная приёмка запускалась дважды; первый прогон прерван для исправления IMPORTANT финального ревью, второй — после зелёных style/strict/полного PHPStan для синхронизации с новым master. На объединённом коммите последовательно выполнены все три полных набора PHPUnit, style/strict, focused PHPStan и полный CI. На Stage 1 CI style выявил 3 файла (использовался другой focused config); исправлено. На промежуточном merge-коммите CI обнаружил 2 старых SSR-проверки нового отчёта; перенесены на shell + API, red воспроизведён, 20 тестов/341 assertions green, итоговый CI green. Хостовый Vitest EACCES в root-owned `.vite-temp` решён запуском в контейнере.

## Ревью

- Внутренние BLOCKER 0, IMPORTANT 6 (все исправлены: Stage 1 tenant scope удалённых, Stage 2 canonical URL и sticky CSS, иерархия проектов и гонка URL/session, handoff retry/cache).
- Внешнее Claude Code — 3 раунда, все `REVIEW_GREEN`, BLOCKER 0, IMPORTANT 0, пять MINOR исправлены и проверены. Fresh handoff — 1 IMPORTANT по повторной инвалидации кеша (доказан red, green после вызова Action), повторное fresh review — GREEN. Fresh review разрешения upstream-конфликта и переноса отчётных тестов — GREEN.
- FOLLOW-UP — удалённые документы передают операции, не используемые таблицей; при измеренном влиянии на нагрузку сократить DTO отдельной задачей.

## Решение владельца

Ready: PR #3254 "feat(finance): журнал документов ОПиУ на React" — merge into master with automatic production deploy?
Reply: "merge and deploy #3254"

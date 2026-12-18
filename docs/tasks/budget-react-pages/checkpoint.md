## Current checkpoint

Phase: handoff
Status: done (await owner decision)
Stage base commit: 9ee7a3b24
Draft PR: https://github.com/pavelsur07/app-service-finance/pull/3260 (base master)

### Completed
- Общий React-остров всех трёх страниц, шапка и сетка, формы, меню, фильтры, таблица план–факт; удалён прежний Twig/JS рендеринг.
- По уточнению Владельца за основу взяты «Операции ДДС» и общие React-компоненты.
- Передача props и расчётов проверена тестами Budget, первое требование к острову доказано красным тестом.

### Checks and baseline
- BudgetPagesTest до правок: 35 тестов, 316 assertions; новый тест общего острова — красный (нет корневого элемента).
- Frontend baseline: 72 теста Budget; хостовой запуск Vitest не имеет права записи, через контейнер прошёл.
- После правок: 171 PHP-тест Budget, 1066 assertions; frontend lint/build, 323 unit-теста прошли; Twig — 427 файлов.
- TypeScript прямой tsc: три ошибки в существующих файлах `_legacy/Dashboard`, в Budget ошибок нет.
- Focused PHP CS Fixer: 0 нарушений в 5 файлах.
- Chromium smoke (HTML из PHP-тестов, локальные собранные assets, тестовые ответы для API): три страницы, формы, роли, переименование, фильтры, периоды, мобильная таблица, 409, malformed rename JSON и положение поповеров при 390/1150 px.

### Review status
- internal round 1: BLOCKER 0; IMPORTANT 2 (конфликт сетки/копирование, геометрия поповера), MINOR 1 (ответ переименования); все исправлены, frontend lint/build/78 тестов Budget и повторный браузерный smoke прошли.
- FOLLOW-UP: существующий Twig показывал стрелки отклонения у неденежных KPI; семантика унаследована, не изменялась.
- internal round 2: REVIEW_GREEN, открытых BLOCKER/IMPORTANT нет.
- external Claude round 1: REVIEW_GREEN, BLOCKER 0, IMPORTANT 0, 2 MINOR по доступности кнопок исправлены. Полный committed diff передан напрямую, включая vite.config.js.

### Checks after external review and CI
- Первый CI Static analysis: `BudgetPagesTest.php:136`, PHPStan переносил сужение типа с предыдущего HTTP-ответа. Изменён тест: сохраняет разные ответы и проверяет тип контракта; focused PHPStan — зелёный, 36 тестов BudgetPagesTest / 298 assertions, CS Fixer — зелёный.
- Первый make site-accept прерван на PHPStan после обнаружения CI-ошибки для применения исправлений; CS/style и strict types были зелёные. Контейнер автоматически удалён.
- Два MINOR внешнего ревью исправлены: связи aria-describedby и подпись мобильного переключателя.

### Final checks
- `make site-accept` — exit 0, valid true; PHPStan, CS, strict types, PHP unit 5411, integration 3507, functional 1836.
- CI на `0ae282c11` — success (run 50376582413), frontend lint/build/unit 323, повторный browser smoke — success.
- После появления PR #3259 в master (`9146ddd9a`) синхронизирована база, разрешён конфликт только changelog. Повторные 171 тест Budget, focused PHPStan, frontend lint/build/unit, Twig и Chromium — зелёные; код Budget неизменен, миграций в diff нет.
- Отчёты: stages/stage-2.md, handoff.md.

### Exact next action
- После Ready и команды Владельца `merge and deploy #3260` выполнить merge/deploy и post-deploy acceptance.

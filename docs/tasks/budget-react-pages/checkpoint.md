## Current checkpoint

Phase: Stage 2 / handoff
Status: checking
Stage base commit: 6945354b3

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

### Exact next action
- Commit/push/Draft PR, полный make site-accept, внешнее ревью и handoff.

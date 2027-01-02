# Общие справочники модулей

База a5f38d7db, исходный TASK из origin/docs/reference-picker. Один PR для Stage 0–3. До кода в контейнерах site-frontend npm run test:unit -- reference-picker modules/balance modules/deals modules/payroll modules/budget — 330/330, site-php-cli php bin/phpunit tests/Functional/Company/Controller/Api/CounterpartySearchControllerTest.php — 5/5. Эталоны Document/OperationRow, Cash/OperationFields, CashflowView. Исходные снимки и опись из reference-picker совпадают с веткой задания.

## Сверка inventory и наборы до перевода

F — ReferenceField, C — ReferenceCell, P — ReferencePill. Для пустого значения allLabel только где разрешалось. id — исходные ключи, группы для навигации не расширяют набор. При открытии сохранённый id не нормализуется. Дерево по parentId или level, подсказка hint, остаток aside. Пары ограничиваются известным значением второго поля, без автоматического выбора.

| Место | До изменений и настройки |
|---|---|
| Общий поиск контрагента | До двух символов нет серверной выдачи. Активные своей компании по q. При открытии одним запросом по ≤5 id из localStorage, тот же доступ и только активные. |
| Balance DocumentLines | C дерево стороны, цепочки статей и счетов. accounts без archived и taken других строк. Архивный выбранный остаётся. Остаток кроме opening, autoOpen, создание по праву. |
| TargetLines | C choices без архивных, основного и занятых в других строках. |
| RuleRow | C accountsFor, money без занятых либо counter с parent или не marketplace. Сверху suggested и options, создание по rule.create, ссылка кроме money. |
| AccrualRow | C view.accounts с suggested и ссылкой. |
| ReviewGroup, OperationCard, ExceptionDialog | C counter и рекомендации group.options, part.options, rule.options соответственно. В ReviewGroup ссылка. Контрагент ExceptionDialog уже DirectoryReference без добавления. |
| AccountDialog | F активные kind article из list.articles, поля с проводками закреплены. |
| ArticleModal | F корень и результат groups, без своей ветки, активные группы с достаточным запасом глубины до 4, при содержимом та же сторона. |
| JournalFilterBar, CardView | P accounts своего ответа, включая доступный архив карточки, все счета. Дополнительно P authors журнала плюс все авторы. Вид, источник и даты прежние. |
| Deals DealFormView, Contract | F DirectoryReference с поиском и добавлением для клиента, пусто допустимо. Ответственный members. Проект projects, центры pairs выбранного проекта. Подтверждённая неизменённая пара сохраняется. Тип и канал — перечисления. |
| Charges, ChargeTypeFormView | C типы активные, старый отключённый виден. Подпись по expenseMappings. C/F видимые LEAF_INPUT расхода из costSettings, без превращения умолчания в ручной выбор. |
| DealDialogs, FinancialPanel, SaleFields, PaymentFields, Payments | C/F активные типы, статьи дохода или расхода по контексту, исходные cashCategories, card.items и общий расход, receipts, выплаты с доступным остатком. Сохранить FormData и блокировки. |
| FinancialRegistry | P клиент по поиску. Отдельного фильтра типа сделки нет, канал и показатели — константы. |
| Payroll Allocation | C видимые LEAF_INPUT только EXPENSE. Все проекты компании без ЦФО, иначе разрешённые для центра, без дубликатов внутри shares или bonuses. Центры активные с учётом обоих распределений. Группы только для навигации, кроме CODE_GENERAL. |
| PayrollView | F активные сотрудники вне текущей ведомости. |
| BudgetSlicePills | P projectOptions(pairs,center) и centerOptions(pairs,project), null все. Группы со своей парой выбираются точно, остальные предки только навигация. |
| PlanFactToolbar | P несколько projectOptions с вложенными и centerOptions, явная группа включает детей, пустое применение запрещено, все → [] по selectedQuery. |
| BudgetRulePanel, BudgetFillDialog | F targets строки ввода, bases все денежные включая итоги и показатели. Оставить первый вариант и выручку. Открытый список BudgetFillArticles сохраняет групповые действия и исключение locked. |
| Следующие PR | Stage 4 BankAccountsCard, организации 1С, counterparties/partners, SKU, товары, категории и метки маркетплейсов. Stage 5 несколько статей ДДС и ОПиУ. Не менять здесь. |

## Данные

Только чтение через codex-psql-ro. Проект с детьми той же компании, текущие deal_terms и последняя ревизия каждой ведомости по компании и периоду. Одна строка считается один раз по ключам shares и bonuses. Сделок 0, строк 0. Исторический замер. Для Deals и Payroll действует дополнение ниже.

~~~sql
WITH groups AS (SELECT DISTINCT company_id, parent_id AS id FROM project_directions WHERE parent_id IS NOT NULL), latest AS (SELECT DISTINCT ON (company_id, period) company_id, snapshot FROM payroll_revision ORDER BY company_id, period, version DESC) SELECT (SELECT count(*) FROM deal_terms t JOIN groups g ON g.company_id=t.company_id AND g.id=t.project_id) AS deals, (SELECT count(*) FROM latest l CROSS JOIN LATERAL jsonb_array_elements(l.snapshot::jsonb->'lines') x WHERE EXISTS (SELECT 1 FROM groups g WHERE g.company_id=l.company_id AND (jsonb_exists(x->'shares',g.id::text) OR jsonb_exists(x->'bonuses',g.id::text)))) AS payroll;
~~~

## Этапы, приёмка и ревью

- Stage 0 HIGH-LOCAL, база a5f38d7db. 0.1 серверный поиск id под действующим гейтом, 0.2 общая панель. DoD регрессия до ввода, один запрос, исключение чужих, архивных и удалённых. Проверить PHPUnit Company, Vitest reference-picker, изоляцию и отказ сети.
- Stage 1 HIGH-LOCAL. 1.1 цепочки статей на сервере, 1.2 семь ячеек, 1.3 формы и фильтры. DoD все ограничения выше, длинные суммы, создание и возврат. PHPUnit Balance и Vitest balance, проверка N+1, архива и taken.
- Stage 2 HIGH-LOCAL. 2.1 отдельно данные деревьев, 2.2 сделки, 2.3 зарплата. DoD наборы id неизменны, обе стороны пары, уведомление об очистке, без подстановки. PHPUnit и Vitest обоих модулей, проверка сохранения без правок и прав чтения.
- Stage 3 HIGH-LOCAL. 3.1 иерархия разреза, 3.2 план-факт и правила. DoD точные пары, все и ничего, денежные основы. PHPUnit и Vitest budget, проверка точного id и неизменности расчётов.

Нумерация по заданию владельца. Серверные изменения проверять отдельно до клиентских внутри каждого этапа. Для этапов lint, типы, PHPStan затронутых файлов, самопроверка и внешний обзор по §7.2. Handoff — полные гейты, независимые ревью, Chromium 1920/1280/1024/768/390 × 1080/768/600, ширины и сравнение id на одинаковых данных. Без слияния до решения владельца.

## Дополнение к PR #3418
До правки SSH vf-prod-codex не разрешается. Повторный замер недоступен. Baseline PayrollTest 14/14, Vitest allocationChoices, references и slice 15/15.
- Stage 6 HIGH-LOCAL от 0591bae1f. 6.1 CompanyFacade и Deals, 6.2 Payroll. Приёмка PHPUnit и PHPStan. Проверить границы компании, CODE_GENERAL с детьми, прежний id в своём поле и отказ переноса на новый месяц.
- Stage 7 MEDIUM. 7.1 выбор в Deals и Payroll, 7.2 ошибки строки и пустой новый сотрудник. Приёмка Vitest, tsc, lint, build. Проверить группы с парой, кнопку добавления, неизменность Budget. Затем полные проверки и ревью PR.

## Дополнение после внешнего ревью
- Stage 8 HIGH-LOCAL от 8bfbd75fa. 8.1 Сервер проверяет замену группы в акте по условиям на дату. Приёмка PHPUnit Deals, недопустимые пары и пустой проект отклоняются, договор неизменён.
- Stage 9 MEDIUM. 9.1 DealPair в акте только при группе на дату. Приёмка Chromium, сборка, tsc, lint, Vitest. Проверить смену даты и отсутствие автоподстановки.

## Stage 4 — отдельный PR от d3c92e38c

Подготовка сервера вынесена в Stage 10, поскольку номера 6–9 заняты. Изменения интерфейса остаются в Stage 4. Образцы выбора в Balance, Payroll, Budget. Baseline до правок — DocumentsApiTest и StatementLinkFacadeTest 12/12, Vitest modules/onec modules/company modules/marketplace reference-picker 254/254. До правок SSH не разрешил vf-prod-codex. После восстановления доступа оба запроса выполнены 02.01.2027, все шесть показателей равны 0. Данных не меняли.

- Stage 10 HIGH-LOCAL от d3c92e38c. 10.1 Выдать активные счета своей компании для карточки с банковскими счетами всех валют. Сохранить фильтр BankSync и запрет привязки другой валюты. Приёмка PHPUnit, PHPStan, стиль, OpenAPI.
- Stage 4 HIGH-LOCAL. 4.1 Привязка счёта в ячейке, просмотр организаций и фильтр подключений. 4.2 Исполнитель и передача в партнёрах. 4.3 SKU, категории, метки и товар. 4.4 Уборка устаревших окон и проверка описи. Приёмка Vitest, Chromium, tsc, lint, build. Проверить совпадение id, сохранение без изменений, 400 px, края экрана, телефон, поиск и лимиты. Финал — полные гейты и ревью.

### Сверка значений до изменений

- 1С. Счета активны в своей компании, валюта совпадает, у исчезнувшего банковского счёта только прежняя привязка. Разрешено снять. Документы выбирают подключение из connections, в том числе отключённые. Организации в карточке перечислены все, загрузка переключается по одной.
- Компания. Исполнитель, источник и получатель передачи из data.team плюс пустое значение. В counterparties поиск по строке и тип контрагента из перечисления. Switcher вне задания.
- Маркетплейсы. SKU из items по url отчёта, идентификатор value, поиск по SKU, артикулу и названию, выбранные впереди, maxSkus. Категории из refs.categories плюс none. Метки из tags, режим любой/все там, где он был. Самовыкуп принимает один товар из серверного поиска. Канал и площадка остаются перечислениями. Расчёты и загрузка отчётов без изменений.

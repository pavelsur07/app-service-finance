# Общий выбор справочников

База de407e1dd, исходники задания из origin/docs/reference-picker без правок. Baseline `docker compose exec -T site-frontend npm run test:unit -- placement category-tree uiRules` — 23/23. Проверка §7 через codex-psql-ro до кода, document_operations JOIN pl_categories ON category_id = id, type <> LEAF_INPUT — 0 операций, SUBTOTAL 0, KPI 0, документов 0.

## Сверка и доступные значения до изменения

С 91b7e52a ничего из «1» не исчезло. Новый money-accounts выбирает только валюту, account-balances открывает панель счёта. В OperationFields учитывать обновлённый выбор основного счёта. Пропуски описи помечены +. В balance/ExceptionDialog единственный внешний импорт удаляемого поля, заменить только подключение. Остальные «2» и используемые Twig оставить.

Ниже множества заданы по источникам и предикатам, чтобы сравнить одинаковые ответы любой компании. F = ReferenceField, P = ReferencePill, C = ReferenceCell, I = содержимое без портала. Один id, если нет ×. Д = дерево ДДС без групп, Н = направление и both с возможностью показать все, К = поиск контрагента по имени или ИНН плюс сохранённая подпись, П = проекты с disabled=false, Ц = доступные центры для проекта. У каждого места сохранить прежнюю возможность очистки, исходный id вне списка только отображать.

| Место | Настройка и исходное множество |
|---|---|
| cash operation | F Д Н, К, П, Ц, все options.accounts |
| SplitsPage | C Д Н, направление операции |
| transfer | F дважды options.accounts действующие, подпись с валютой |
| transactions-list FilterBar | P accountItems, все узлы статей включая группы с includeChildren, counterparties и К, строка все |
| AssignmentControls | C Д при одной строке строго её направление или both, массово все Д, К, только projectPairs с составным ключом |
| CategoryPanel | I Д Н, быстрые suggested и recent |
| Decision | C Д из дерева проверки |
| PlanForm | F Д строго по типу или both, К, ключи data.accounts и любой счёт |
| + FillRows | C только счета валюты строки |
| auto-rules form | F Д Н по типу, К в назначении и условиях, П, responsibility_centers, счета условия из ответа |
| auto-rules list | P все узлы статей, включая группы |
| aliases | F К |
| cashflow-categories | F все узлы подготовленного дерева родителей + корень, все plCategories по level |
| GroupChartPage | C только свободные codes, ключ code, path |
| UploadPages | F все accounts файла |
| RunForm | F × счета и правила запуска, сохранить пустой набор |
| + partner/PartnerCash | F form[k] кроме direction, исключить disabled, статья строго flow или both, сохранить name |
| finance document HeaderFields | F К, П, Ц |
| OperationRow | C П, Ц, до правки UI листья categories, сервер любая статья компании, после §7 только LEAF_INPUT |
| documents-list | P все узлы категорий с группами, choices.projects с selectable, responsibilityCenters, counterparties и К |
| pl-categories | F options.parents + корень |
| TemplateMappingPage | C только row.candidates + не сопоставлять |
| + ImportPage | F sources, обязательный sourceCompanyId |
| CashflowView | P × проекты и центры отчёта, пусто исключает все |
| + PlReportFilterBar | P × projects и centers, null все, [] ни одного |

## API и окно

ReferenceField/Pill/Cell принимают items (id, name или label, parentId, level, hint, code, aside, section, selectable, disabledReason, archived), value/onChange либо selectedIds/onApply, placeholder, allLabel, search.load, настройку создания, buttonProps. Предикат задаёт адаптер источника. Один ReferencePanel для дерева, списка и встроенного режима. Использовать matches/visibleRows из category-tree и treeFromFlat из dds_tree_rows. Размеры s 200 и m 400, справочник m, общая сетка 400 + 16 + 400.

placement.js сохраняет gap 4, margin 8, выравнивание справа у края и up/down. Добавить независимую ширину, минимум шапка + подвал + 180, при нехватке по обе стороны перекрытие поля. Привязка fixed в портале, выбор стороны и замер на открытии и resize visualViewport, scroll двигает координаты, IntersectionObserver закрывает при потере якоря. До 768 полноэкранный режим. Те же координаты для FilterPill и DropdownMenu.

## Контракт API

POST /api/projects, FINANCE_WRITE, CSRF, запрос name и parentId, ответ id и название созданного проекта, 403 доступ, 422 ошибки полей. SaveProjectDirectionAction сохраняет код и правила родителя. POST /api/counterparties без смены контракта. DocumentCard.options.categories расширить selectable, при новом назначении итогов 422 у categoryId. Миграций нет.

## Stage 1. Общее окно (MEDIUM)

stage_base_commit de407e1dd. 1.1 тесты и размещение, 1.2 выбор, клавиатура, стили и ESLint. Готово при зелёных тестах shared, lint и tsc. Ревью фокуса, отмены и дерева.
## Stage 2. Сервер (HIGH-LOCAL)

2.1 регрессия §7 и валидация, 2.2 создание и права. Проверить PHPUnit Finance, Company и ModuleWriteGateCoverageTest, схему, изоляцию и сохранённые ссылки.
## Stage 3. Cash (MEDIUM)

3.1 формы и ячейки, 3.2 фильтры и массовые операции. Проверить cash, lint, tsc, сопоставить множества таблицы и сериализацию.
## Stage 4. Finance (MEDIUM)

4.1 документы и фильтры, 4.2 категории, отчёты, удаление заменённых полей и документация. Проверить finance и shared, lint, tsc, отсутствие старых импортов.
## Приёмка

Полные гейты AGENTS и CLAUDE.frontend, внутреннее и внешнее ревью. В браузере измерить поля и окна на экранах, все сочетания 1920/1280/1024/768/390 × 1080/768/600, модалки, скролл, клавиатуру, 300 статей и 5000 контрагентов, сравнить все 16 снимков. Один PR до запроса merge and deploy.
Stage 2 base 251b26f69. Дополнение контракта до реализации — обязательный UUIDv7 id формы, повтор с теми же данными 201, конфликт ключа 409.
Stage 3 base 39a5c5df4, cash baseline 204/204.
Stage 4 base 778c3fbb6, finance baseline 77/77.

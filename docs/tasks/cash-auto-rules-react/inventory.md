# Опись раздела «Автоправила ДДС» для перевода на React 1:1

Снимок кода: worktree `app-service-finance-auto-rules`, 18.12.2026. Пути — от `site/`, если не указано иное.
Номера строк — текущие; при правках сверять.

Условные обозначения: **R** = `module.finance.read` (`ModuleAccess::FINANCE_READ`), **W** = `module.finance.write` (`ModuleAccess::FINANCE_WRITE`).
Все контроллеры — `src/Cash/Controller/Transaction/`, шаблоны — `templates/cash_transaction_auto_rule/`.
Компания везде — `ActiveCompanyService::getActiveCompany()`; сущности ищутся только с `companyId` (`CashTransactionAutoRuleRepository::findOneByIdAndCompanyId`, :31), чужое → 404.

## 0. Карта маршрутов

| Имя | Путь | Методы | Права | Контроллер |
|---|---|---|---|---|
| `cash_transaction_auto_rule_index` | `/cash-transaction-auto-rules/` | GET | ROLE_USER | CashAutoRuleIndexController |
| `cash_transaction_auto_rule_new` | `/cash-transaction-auto-rules/new` | GET, POST | ROLE_USER; POST → W; `?candidate`/`?fromTransaction` → R | CashAutoRuleNewController |
| `cash_transaction_auto_rule_edit` | `/cash-transaction-auto-rules/{id}/edit` | GET, POST | ROLE_USER; POST → W; `?exclusion` → R | CashAutoRuleEditController |
| `cash_transaction_auto_rule_check` | `/cash-transaction-auto-rules/{id}/check` | GET | ROLE_USER | CashAutoRuleCheckController |
| `cash_transaction_auto_rule_quality` | `/cash-transaction-auto-rules/{id}/quality/{revision}/{metric}` | GET | ROLE_USER + R | CashAutoRuleQualityController |
| `cash_transaction_auto_rule_company_quality` | `/cash-transaction-auto-rules/quality` | GET | ROLE_USER + R | CashAutoRuleCompanyQualityController |
| `cash_transaction_auto_rule_coverage_operations` | `/cash-transaction-auto-rules/quality/operations/{metric}` | GET | ROLE_USER + R | CashAutoRuleCompanyQualityController (тот же __invoke) |
| `cash_transaction_auto_rule_candidates` | `/cash-transaction-auto-rules/candidates` | GET | ROLE_USER + R | CashTransactionAutoRuleCandidateController |
| `cash_transaction_auto_rule_candidate_dismiss` | `/cash-transaction-auto-rules/candidates/dismiss` | POST | W (без ROLE_USER-атрибута) | CashAutoRuleCandidateDismissController |
| `cash_transaction_auto_rule_phrase_request` | `/cash-transaction-auto-rules/candidates/phrases` | POST | W | CashAutoRulePhraseRequestController |
| `cash_merchant_aliases` | `/cash-transaction-auto-rules/merchant-aliases` | GET, POST | R; POST → W | CashMerchantAliasController |
| `cash_transaction_auto_rule_disable` | `/cash-transaction-auto-rules/{id}/disable` | POST | ROLE_USER + W | CashAutoRuleDisableController |
| `cash_transaction_auto_rule_delete` | `/cash-transaction-auto-rules/{id}/delete` | POST | ROLE_USER + W | CashAutoRuleDeleteController |
| `cash_transaction_auto_rule_enable` | `/cash-transaction-auto-rules/{id}/enable` | POST | ROLE_USER + W | CashAutoRuleEnableController |

Замечания по правам (важно для 1:1):
- index, check — **без** `FINANCE_READ` (только ROLE_USER). quality/company_quality/candidates — с R.
- В Twig проверки W: `is_granted('module.finance.write')` в candidates.html.twig (:48, :102, :121, :131, :185, :231), quality.html.twig (:8), merchant_aliases.html.twig (:11). На index кнопки «Добавить»/меню действий показываются **всем** — 403 будет только на POST.
- `{id}` в new/edit/check/disable/delete/enable без requirements (любая строка; несуществующий → 404 из репозитория). У quality: `id` — UUID-regex, `revision` — `[1-9]\d*`.

Смежные маршруты не этого раздела (вкладка операций ДДС, `/finance/cash-transactions/auto-rule-apply`): `cash_transaction_auto_rule_apply_page` (GET, R), `cash_transaction_auto_rule_run_preview` (POST, W), `cash_transaction_auto_rule_apply_enqueue` (POST, W) — контроллеры `CashAutoRuleApplyPageController`, `CashAutoRuleRunPreviewController`, `CashAutoRuleEnqueueController`, шаблоны `templates/transaction/auto_rule_apply*.twig`. В опись не входят; из раздела на них ссылок нет (текст формы правила только упоминает «отдельное действие», _form.html.twig:80).

Общие компоненты лейаута, которые используются на всех страницах: `base.html.twig`, `partials/_page_header.html.twig` (title, pretitle, блок actions), `partials/_breadcrumbs.html.twig` (только new/edit), `partials/_pagination.html.twig` (подпись «Показано с X по Y из N», окно ±2, `…`, aria-label «Назад»/«Вперёд», params по умолчанию = весь текущий query), `partials/_flash.html.twig` (flash → Bootstrap toast, 5 с, `aria-live="assertive"`).

---

## 1. Список правил — `cash_transaction_auto_rule_index`

Контроллер: `CashAutoRuleIndexController.php` (46–141). Шаблон: `index.html.twig`. Заголовок/title: «Автоправила ДДС».

### 1.1 Query-параметры

| Имя | Умолчание | Обработка | Неверное значение |
|---|---|---|---|
| `category` | — | id статьи из `findTreeByCompany` (:58–65) | чужой/несуществующий id молча игнорируется (фильтра нет), но значение уходит обратно в `filters.category` |
| `includeChildren` | — | `'1'` → статья + все потомки (:68–76) | иное — без потомков |
| `action` | — | `CashTransactionAutoRuleAction::tryFrom` (FILL/UPDATE) | игнор |
| `operationType` | — | `CashTransactionAutoRuleOperationType::tryFrom` (INFLOW/OUTFLOW/ANY) | игнор |
| `status` | `active` | `active` / `disabled` / `all` (:79–87) | → `active` |
| `q` | `''` | trim; поиск ILIKE по имени правила, имени контрагента правила, `value` условия и имени контрагента условия (подзапрос EXISTS), `%_\` экранируются (Repository :156–176) | — |
| `page` | 1 | `max(1,(int))`; выход за диапазон прижимается к последней странице (Repository :76–79) | — |
| `from`, `to` | 1-е число текущего месяца / сегодня | `CashAutoRuleQualityPeriod::fromStrings` (`src/Cash/Application/DTO/CashAutoRuleQualityPeriod.php`) — строго `Y-m-d` | **HTTP 422** (`UnprocessableEntityHttpException`: «Укажите дату в формате ГГГГ-ММ-ДД.» / «Начальная дата периода позже конечной.») — вся страница списка падает в 422 |

Семантика статуса (Repository :149–153): «активные» = `isActive OR suggestionOnly`, «отключённые» = `!isActive AND !suggestionOnly`.
Порядок — `createdAt ASC, id ASC` (не priority!). Размер страницы — **50** (`LIST_PER_PAGE`, :30).

### 1.2 Данные

- `CashflowCategoryRepository::findTreeByCompany($company)` — статьи для фильтра и дерево `CashflowCategoryTreeBuilder::build`.
- `CashTransactionAutoRuleRepository::paginateByCompany(...)` (:57) → Pagerfanta; `loadListDetails` (:91) догружает условия (+контрагент, счёт), статью (+дети), контрагента, проект.
- `CashAutoRuleQualityQuery::summarize($companyId, $ruleIds, $period)` (`src/Cash/Infrastructure/Query/CashAutoRuleQualityQuery.php`:185) → `[ruleId][revision] => CashAutoRuleQualityCounts{assigned, corrected, conflicts, confirmed, unknown, matched}`; контроллер добавляет нулевую строку для текущей ревизии (:100) и сортирует ревизии по убыванию.
- `CashTransactionAutoRuleTargetValidator::categoryIssue($item)` — текст проблемы статьи (см. §2.6).
- `ruleUsage` (:103–107): «Нет совпадений среди обработанных операций» (активно, окно наблюдения полное — `hasCompleteEvaluationWindow`, правило не менялось после `from`, matched=0) или «Есть совпадения без назначений» (matched>0, assigned=0).
- `hasAnyRule` = `countByCompany > 0`.
- `observedSince` = `CashAutoRuleQualityQuery::observedSince` (:248).
- `responsibilityCenterLabels` = `array_flip(CashAutoRulePage::getResponsibilityCenterChoices(...))` → `id => "Имя [КОД]"` (только активные ЦФО).
- `actionOptions`: FILL «Безопасно заполнить пустые поля», UPDATE «Безопасно заполнить пустые поля (legacy UPDATE)».
- `operationOptions`: Отток, Приток, Любое (`label()`).
- `qualityMetrics` = ASSIGNED, CORRECTED, CONFLICTS.

### 1.3 Что видит пользователь

Шапка (`_page_header`, :5–41), кнопки справа по порядку:
1. «Качество» → `cash_transaction_auto_rule_company_quality {from, to}` (:7).
2. Форма поиска GET (role="search"): все непустые `filters` кроме `q` — hidden (сравнение с `''`, не truthy: «0» не теряется), `<input type="search" name="q">` placeholder «Название, контрагент, условие», aria-label «Поиск правил», кнопка «Найти». Страница не переносится (сброс на 1).
3. «Продавцы в выписках» → `cash_merchant_aliases`.
4. «Кандидаты правил» → `cash_transaction_auto_rule_candidates` (btn-outline-primary).
5. «Фильтры» (иконка ti-filter) — открывает offcanvas `#auto-rule-filters-offcanvas`.
6. «+ Добавить» → `cash_transaction_auto_rule_new` (btn-success).

Подзаголовок (:43–50): «Назначения за dd.mm.yyyy — dd.mm.yyyy и последующие ручные исправления.» + «Учёт конфликтов начнётся при первой обработке операции.» (observedSince null) или «Конфликты учитываются с dd.mm.yyyy.» (from < observedSince).

Таблица `.card.auto-rule-list > table.auto-rule-table` (fixed layout), колонки: **Правило | Назначает | Назначено | Исправлено | Конфликты | Приоритет | (меню)**. Заголовки метрик — `metric.shortLabel`, `title` — `metric.label` (тест сверяет точный список th).

Строка (`text-muted`, если mode=disabled):
- Колонка «Правило»:
  - имя (`.auto-rule-table__name`, fw-semibold);
  - строка условий: бейдж `bg-secondary-lt` с типом операции (если не ANY), затем условия через « · »: `[Группа. ]Поле оператор значение`. Префикс группы — только для не-REQUIRED («Альтернатива. », «Исключение. »). Поле — `field.label()`; оператор — `operator.label()` (`=`, `>`, `<`, `от`, «содержит», …), для INN всегда `=`. Значение: valueless → пусто; COUNTERPARTY/MERCHANT_COUNTERPARTY → имя контрагента или «—»; MONEY_ACCOUNT → имя счёта или «—»; IS_TRANSFER → «да»/«нет»; DATE/AMOUNT → для DATE формат d.m.Y только если значение строго `YYYY-MM-DD` (иначе как есть, без 500), BETWEEN → «X до Y»; иначе `«value»`. Пример из теста: «Дата от 01.01.2026 до 31.01.2026», «Назначение содержит «Яндекс Директ»». Нет условий и ANY → «Без условий» (:74–94).
  - `categoryIssues[id]` — `text-warning small`;
  - если `item.duplicateConditions` не пуст — «Повторяются условия. Проверьте влияние повторов на приоритет.»;
  - бейдж режима `mode.label`: «Отключено» / «Предлагать статью» (`bg-blue-lt`) / «Применять автоматически» (`bg-secondary-lt`);
  - `ruleUsage` (small text-secondary);
  - бейдж «legacy UPDATE» (`bg-warning-lt`) при action=UPDATE.
- «Назначает»: статья (`cashflowCategory.name` или «—»); контрагент с иконкой `ti-building-store`, обрезка `.auto-rule-table__clamp` с полным именем в `title`; строка «Проект: … · ЦФО: …». ЦФО: метка из `responsibilityCenterLabels`, иначе при заполненном id — «ЦФО недоступен или архивирован».
- Метрики (3 колонки): для **каждой** ревизии из `qualityCounts[id]` (по убыванию) строка: ссылка-число → `cash_transaction_auto_rule_quality {id, revision, metric, from, to}`, `aria-label="{label}, версия {N}"`, и `<small>вер. N</small>`.
- «Приоритет»: `item.priority`.
- Меню (`.dropdown.position-static`, у последней строки `dropup`; кнопка «⋯» svg, aria-label «Действия»):
  - «Проверка» (ti-list-search) → `cash_transaction_auto_rule_check {id}`;
  - «Редактирование» (ti-pencil) → `cash_transaction_auto_rule_edit {id}`;
  - mode ≠ disabled: «Отключить» (ti-ban) — открывает модалку `#disable-modal-{id}`; mode = disabled: ссылка «Проверить и включить» (ti-player-play) → `cash_transaction_auto_rule_edit {id}`;
  - divider; «Удалить» (ti-trash, text-danger) → модалка `#delete-modal-{id}`.
- Модалки (`_confirm_modal.html.twig`): заголовок «Подтверждение», body, форма POST с `_token`, кнопки «Отмена» (dismiss) и submit.
  - отключение: «Отключить правило «{name}»? Для повторного включения потребуется предпросмотр.», кнопка «Отключить» `btn-warning`, CSRF id `'disable' ~ id`;
  - удаление: «Удалить правило «{name}» безвозвратно? Вместе с ним удалятся его условия.», кнопка «Удалить» `btn-danger`, CSRF id `'delete' ~ id`.

Пустые состояния (:198–214), colspan = 4 + метрики:
- правила есть, фильтр пуст: «По заданным условиям ничего не найдено.» + ссылка «Показать все правила» → `index {status: 'all'}` (именно all, не сброс);
- правил нет: «Автоправил пока нет.» + «Создать первое» → `new`.

Футер: `_pagination` (params = весь query).

Offcanvas «Фильтры» (:224–293), GET-форма, autocomplete off; hidden `q` если непуст. Поля:
- «Статистика с» `date name=from`, «Статистика по» `date name=to`;
- «Статус» `select name=status`: Активные / Отключённые / Все;
- «Статья ДДС» — `partials/_dds_tree_picker.html.twig` поверх `<select name=category class=dds-picker__native>` (первая опция «Все статьи»), `pick: 'any'` (можно выбрать группу), `children_name: includeChildren` — hidden `includeChildren=1` включается при выборе группы, `flow_labels` пустые, `empty_note` ''. JS — `assets/dds_tree_picker.js`;
- «Действие» `select name=action`: «Все действия» + actionOptions;
- «Тип операции» `select name=operationType`: «Все типы» + operationOptions.
- Кнопки «Применить» (submit), «Сбросить» → `index` без параметров (статус вернётся к active).

Мутаций на странице нет, кроме POST из модалок (§10).

---

## 2. Форма правила — `cash_transaction_auto_rule_new` / `cash_transaction_auto_rule_edit`

Контроллеры: `CashAutoRuleNewController.php` (47–92), `CashAutoRuleEditController.php` (43–83). Общая логика — `src/Cash/Http/CashAutoRulePage.php`. Шаблоны: `new.html.twig`, `edit.html.twig`, `_form.html.twig`, `_condition_row.html.twig`, `_rule_impact.html.twig`, `_rule_diagnostics.html.twig`. Stimulus: `assets/controllers/auto_rule_conditions_controller.js`.

### 2.1 Параметры и подготовка

**new** (title/хлебная крошка «Новое автоправило»; крошки: Главная → Финансы → Автоправила ДДС (`index`) → Новое автоправило):
- POST требует W (:51–53).
- Черновик: `SaveCashTransactionAutoRuleAction::createDraft($company, $actorId, $draftId)` — id = POST `draftId` **только** при `intent=confirm` и валидном UUID, иначе новый UUIDv7; action FILL, operationType ANY, comparisonVersion NORMALIZED (2), mode по умолчанию из сущности (AUTOMATIC).
- `?candidate=<key>` (только GET, требует R): `CashRuleCandidateDraft::fill($rule, $key, $categories)` (`src/Cash/Application/Service/AutoRule/CashRuleCandidateDraft.php`:34). key — 64-hex ключ кандидата или UUID задачи поиска фразы. Заполняет статью, имя «{valueLabel} → {статья}» (≤255), тип операции, условие EQUAL по полю кандидата (контрагент/счёт/значение), доп. условия кандидата; если у кандидата есть evidence или conditions — **mode=DISABLED** и версия 2. Не найден/кандидат из правила → **404 «Кандидат уже недоступен. Обновите список предложений.»**.
- `?fromTransaction=<uuid>` (GET и POST, требует R): `CashTransactionRepository::findOneByIdAndCompanyId`; нет/невалидный → **404 «Операция не найдена.»**. На GET `CashTransactionAutoRulePrefiller::prefill` (`src/Cash/Application/Service/AutoRule/CashTransactionAutoRulePrefiller.php`:29): тип = направление операции; статья = единственная статья сплитов, если не «Не распределено» и есть в списке; имя «Контрагент → Статья»; одно условие: COUNTERPARTY EQUAL контрагент, иначе DESCRIPTION CONTAINS (пустое значение — пользователь выбирает фрагмент сам). На POST карточка-источник рендерится снова (без перезаполнения).
- Форма без явного `action` → POST уходит на текущий URL **с query** (`?fromTransaction`/`?candidate` сохраняются).

**edit** (title/крошка «Изменить автоправило»):
- POST требует W. Правило не найдено → 404.
- Работа идёт с `$original->editableDraft()` (клон с клонами условий, Entity :393); если режим DISABLED — в черновике выставляется AUTOMATIC (:57–59), т.е. форма отключённого правила по умолчанию предлагает «Применять автоматически».
- `?exclusion=<taskId>` (требует R): если это не POST с `intent=confirm` — `CashRuleCandidateDraft::addExclusion($rule, $search)` (:78) добавляет условия-исключения из найденной фразы; проверка: кандидат принадлежит этому правилу и его текущей ревизии, иначе **404 «Предложение для этой редакции уже недоступно.»**. Форме задаётся `action = edit?id&exclusion=…`.
- `responsibilityCenterChoices` включают текущий архивный ЦФО с пометкой « — архив, только сохранение».

Данные для формы (обе страницы): `findTreeByCompany` (статьи), `MoneyAccountRepository::findBy(['company'=>…], ['name'=>'ASC'])`, `CompanyFacade::listProjectDirectionEntities($companyId, treeOrder: false)`, `CashAutoRulePage::getResponsibilityCenterChoices` (`FinancialResponsibilityCenterFacade::getActiveChoices`; метка `"{name} [{code}]"`).

Карточка «Операция-источник» (new.html.twig:16–46, только при `fromTransaction`): Дата (d.m.Y), Счёт, Сумма (`vf_amount(2, inflow?'income':null, signed, currency ₽ для RUB, negate для оттока)`), Контрагент (или «Не распознан»), Назначение (или «—»).

### 2.2 Поля формы (`src/Cash/Form/Transaction/CashTransactionAutoRuleType.php`)

Имя формы `cash_transaction_auto_rule`, CSRF — глобальный `token_id: submit` (`config/packages/csrf.yaml`), поле `cash_transaction_auto_rule[_token]`.

| Поле | Тип | Подпись / help | Choices | Прочее |
|---|---|---|---|---|
| `name` | TextType | «Название автоправила» | — | `empty_data ''`; Entity: NotBlank «Укажите название автоправила.», Length ≤255 «Название не должно быть длиннее {{ limit }} символов.» |
| `priority` | IntegerType | «Приоритет», help «Чем больше число, тем выше приоритет.» | — | |
| `mode` | EnumType CashTransactionAutoRuleMode | «Режим правила», help «Для широких условий начните с предложений. В этом режиме финансист подтверждает только статью ДДС.» | disabled «Отключено», suggest «Предлагать статью», automatic «Применять автоматически» | empty_data = текущий режим |
| `action` | EnumType | «Действие с операцией ДДС» | только FILL «Безопасно заполнить пустые поля»; + UPDATE «… (legacy UPDATE)» если правило уже UPDATE | в шаблоне: при 1 варианте поле скрыто (`d-none`, но отправляется) (_form:16–20) |
| `operationType` | EnumType | «Тип операции» + hint под полем (_form:24) «Для сторно выберите «Приток» или «Отток» по направлению операции, затем «Показать все» в списке статей. При выборе «Любое» действует направление статьи.» | Отток, Приток, Любое (в этом порядке) | источник направления для пикера статьи |
| `cashflowCategory` | CashflowCategoryTreeType (`src/Cash/Form/Transaction/CashflowCategoryTreeType.php`) | «Статья ДДС» | `$options['categories']` (дерево компании); группы `disabled` (кроме текущего сохранённого значения) | required, placeholder «Выберите статью», NotNull «Выберите статью ДДС.», setter игнорирует null; `direction_field: operationType` → пикер фильтрует статьи по притоку/оттоку, кнопка «Показать все»/«Только подходящие» (`assets/dds_tree_picker.js`:399); `picker.empty_note: ''`; row class `mb-3 vf-field--l` |
| `counterparty` | CounterpartyPickerType (`src/Company/Form/Type/CounterpartyPickerType.php`, тема `templates/form/counterparty_picker_theme.html.twig`) | label по умолчанию | `getSelectable(company_id, keep_id)` | `value_type: entity`, placeholder «Не выбран», `search_url /api/counterparties/search`, `keep_id` — текущий контрагент правила (архивный остаётся в списке) |
| `projectDirection` | ProjectDirectionPickerType (тема `form/project_direction_picker_theme.html.twig`, модалка-дерево) | «Направление / проект» | `$options['projectDirections']`, label «— » × (level−1) + имя; узлы с детьми `disabled` | placeholder «Не выбрано», не обязателен |
| `responsibilityCenterId` | ChoiceType | «ЦФО», help «Для выбранного проекта укажите совместимый ЦФО.» | `responsibilityCenterChoices` (label → id) | placeholder «Не выбран»; ошибки пары проекта/ЦФО вешаются на это поле |
| `comparisonVersion` | EnumType (int) | «Сравнение текста» | 1 «Прежнее (версия 1)», 2 «С нормализацией (версия 2)» | attr `data-auto-rule-conditions-target="version"`, `data-action="change->auto-rule-conditions#refresh"`; новое правило — 2, сохранённое — своё значение |
| `conditions` | CollectionType<CashTransactionAutoRuleConditionType> | «Правила» (не выводится, рендер вручную) | — | allow_add/allow_delete, by_reference false; Entity: Count ≥1 «Добавьте хотя бы одно условие.», Valid |

Условие (`CashTransactionAutoRuleConditionType.php`), имена `cash_transaction_auto_rule[conditions][N][…]`:

| Поле | Тип | Подпись | Choices / attr | row_attr class |
|---|---|---|---|---|
| `group` | EnumType | «Группа» | REQUIRED «Обязательное», ALTERNATIVE «Альтернатива», EXCLUSION «Исключение»; empty_data REQUIRED | `condition-group-row` |
| `field` | EnumType | «Поле операции» | см. таблицу ниже; у каждого option `data-legacy-operators`, `data-normalized-operators` (CSV значений операторов из `Field::operators(false/true)`) | `condition-field-row` |
| `operator` | EnumType | «Оператор» | EQUAL «Точно равно», GREATER_THAN «Больше», LESS_THAN «Меньше», BETWEEN «Между», NOT_CONTAINS «Не содержит», CONTAINS «Содержит», прочие — `mb_ucfirst(label())`: «Содержит любую фразу», «Содержит все слова», «Не содержит ни одной фразы», «Начинается с», «Заканчивается на», «Пусто», «Заполнено»; option-attr `data-valueless` (1 для EMPTY/NOT_EMPTY), `data-phrase-list` (1 для ANY_PHRASE/NONE_PHRASES) | `condition-operator-row` |
| `counterparty` | CounterpartyPickerType | label по умолчанию | value_type entity, keep_id, search_url `/api/counterparties/search` | `condition-counterparty-row flex-fill` |
| `moneyAccount` | **EntityType MoneyAccount** | «Денежный счёт» | `$options['moneyAccounts']`, label «Имя (ВАЛЮТА)» | `condition-money-account-row flex-fill` |
| `value` | TextType | «Значение» | maxlength 255 | `condition-value-row flex-fill` |
| `valueTo` | TextType | «Значение до» | — | `condition-value-to-row flex-fill` |

Подписи `field` в селекте: COUNTERPARTY «Контрагент (точное совпадение)», COUNTERPARTY_NAME «Название контрагента», INN «ИНН контрагента (точно)», DATE «Дата операции», AMOUNT «Сумма», DESCRIPTION «Назначение платежа», CURRENCY «Валюта (точное совпадение)», IMPORT_SOURCE «Источник импорта (точное совпадение)», IS_TRANSFER «Внутренний перевод», DOCUMENT_TYPE «Тип документа (точное совпадение)», MONEY_ACCOUNT «Денежный счёт (точное совпадение)»; карточные — `label()`: MERCHANT_NAME «Название продавца в выписке», MERCHANT_COUNTERPARTY «Распознанный продавец», MERCHANT_MCC «MCC», MERCHANT_TERMINAL «Идентификатор терминала», CARD_OPERATION «Вид карточной операции».

Матрица операторов (`src/Cash/Enum/Transaction/CashTransactionAutoRuleConditionField.php`:39–59):

| Поле | Версия 1 (legacy) | Версия 2 (normalized) |
|---|---|---|
| DESCRIPTION, COUNTERPARTY_NAME, MERCHANT_NAME (`isText`) | DESCRIPTION: CONTAINS, NOT_CONTAINS, EQUAL; COUNTERPARTY_NAME: CONTAINS; MERCHANT_NAME: — (карточное) | CONTAINS, NOT_CONTAINS, EQUAL, ANY_PHRASE, ALL_WORDS, NONE_PHRASES, STARTS_WITH, ENDS_WITH, EMPTY, NOT_EMPTY |
| INN | CONTAINS | CONTAINS |
| DATE | EQUAL, BETWEEN | EQUAL, BETWEEN |
| AMOUNT | EQUAL, GREATER_THAN, LESS_THAN, BETWEEN | то же |
| MERCHANT_COUNTERPARTY, MERCHANT_MCC, MERCHANT_TERMINAL, CARD_OPERATION | — (поле недоступно) | EQUAL |
| остальные (COUNTERPARTY, CURRENCY, IMPORT_SOURCE, IS_TRANSFER, DOCUMENT_TYPE, MONEY_ACCOUNT) | EQUAL | EQUAL |

Серверная валидация условия (Entity `CashTransactionAutoRuleCondition.php`:242–415, path → текст): field «Выберите поле операции.»; operator «Выберите оператор.», «Выбранный оператор недоступен для этого поля.»; counterparty «Контрагент должен принадлежать компании автоправила.», «Выберите контрагента.»; moneyAccount «Денежный счёт должен принадлежать компании автоправила.», «Выберите денежный счёт.»; value «Укажите значение условия.», «ИНН должен содержать 10 или 12 цифр.», «Укажите корректную дату.», «Укажите сумму в формате 1000,00.», «Укажите код валюты из трёх заглавных латинских букв, например RUB.», «Укажите идентификатор источника до 32 символов или __MISSING__.», «Для признака перевода укажите true или false.», «Тип документа не может быть длиннее 64 символов.», «Укажите четырёхзначный MCC, номер терминала или вид PURCHASE либо REFUND для выбранного поля.», Length ≤255 «Условие может содержать до 255 символов.»; valueTo «Укажите верхнюю границу диапазона.», «Укажите корректную дату.», «Начало диапазона не может быть позже окончания.», «Укажите сумму в формате 1000,00.», «Начало диапазона не может быть больше окончания.».
Правило (Entity `CashTransactionAutoRule.php`): conditions «Условие повторяется. Оставьте одну строку и проверьте результат.» (:605), operationType «Для карточных признаков выберите направление операции.» (:615), conditions «Условия противоречат друг другу. Правило не сможет сработать.» (:663), «Выбранное значение должно принадлежать компании автоправила.» (:669).
Статья (`CashTransactionAutoRuleTargetValidator::categoryIssue`, :25–50, добавляется на `cashflowCategory` в `CashAutoRulePage::processForm`:49–54): «Статья ДДС недоступна для этой компании.», «Статья ДДС отключена. Выберите действующую статью.», «Системную статью ДДС нельзя назначать автоправилом.», «Выберите статью ДДС без вложенных статей.».
Пара проект/ЦФО (`assertValidChange`, :55–94, на `responsibilityCenterId` через `CashAutoRulePage::validatePairTarget`): «Для проекта автоправила укажите ЦФО.», «Выбранный ЦФО недоступен для автоправила.», «Выбранная пара проекта и ЦФО недоступна для автоправила.».

Трансформеров данных явных нет: enum ↔ value (EnumType), сущности ↔ id (EntityType/CounterpartyPicker value_type entity/ProjectDirectionPicker), `setter` у статьи. Сумма хранится строкой «1 990,00» (формат проверяет Entity).

### 2.3 Разметка формы (`_form.html.twig`)

Порядок: page header `pageTitle` → card → `form_errors(form)` (глобальные ошибки, сюда же DomainException при confirm) → name → priority → row[mode (+action) | operationType + hint] → row[cashflowCategory | counterparty | projectDirection | responsibilityCenterId] → fieldset «Условия» → текст «Проверка охватывает последние шесть месяцев. Для обработки прошлых операций в списке правил есть отдельное действие.» → (после preview) предупреждение, impact, diagnostics, hidden `confirmation`, hidden `draftId` → кнопки.

Fieldset условий (:41–78): `data-controller="auto-rule-conditions"`, `data-auto-rule-conditions-index-value` = последний индекс + 1 (или 0), `data-auto-rule-conditions-prototype-value` = отрендеренный `_condition_row` с `__name__`. Внутри: legend «Условия»; `comparisonVersion` (col-md-6); текст «Должны совпасть все обязательные условия и хотя бы одна альтернатива, если она задана. Любое совпавшее исключение пропускает операцию.»; `form_errors(form.conditions)`; шапка колонок `.condition-head` (только ≥md): «Группа | Поле операции | Оператор | Значение»; контейнер `[data-auto-rule-conditions-target=collection]`; кнопка «+ Добавить условие» (`btn-sm btn-secondary`, `auto-rule-conditions#add`); `[data-auto-rule-conditions-target=summary]` (small, text-break); `<span class="sr-only" aria-live="polite" data-auto-rule-conditions-target="status">`.

Строка условия (`_condition_row.html.twig`): `div.condition-row[data-auto-rule-condition]`; бейдж-номер `[data-condition-title]`; group (col-md-2), field (col-md-3), `.condition-operator-cell` (col-md-2), `.condition-value-cell` (d-flex gap-2: counterparty, moneyAccount, value, valueTo — видим ровно один набор), кнопка удаления `btn-icon btn-ghost-danger` (ti-trash, `[data-remove-condition]`, aria-label/title «Удалить условие»), `form_rest(condition)`. Метки полей на мобильном видимы (`label_attr d-md-none`), на десктопе — только шапка. Скрытие — атрибут `hidden` на row (display:none), «Значение» в `.col` растягивается само.

Кнопки (:92–98): «Проверить» (`name=intent value=preview`, btn-outline-primary) — всегда; после успешного preview — «Подтвердить и включить» (mode=automatic) / «Подтвердить и сохранить» (иначе) (`name=intent value=confirm`, btn-primary); «Отмена» → `index`.

### 2.4 Stimulus `auto_rule_conditions_controller.js` — поведение 1:1

Targets: collection, status, version, summary. Values: index (Number), prototype (String).
- `connect`: для каждой строки `initialize` → `renumber` → `renderSummary`.
- `add` (:29–45): `prototype.replace(/__name__/g, index)`, index++, append, initialize, renumber, summary, фокус на `[id$="_field"]`, status «Условие добавлено.».
- `remove` (:47–52): удалить строку, renumber, summary, status «Условие удалено.». Индексы не переиспользуются (дыры в нумерации имён допустимы).
- `refresh` (change версии): `updateCondition` всех строк + summary.
- `initialize`: change → updateCondition + summary; input → summary; для поля INN ввод в `.condition-value-row input` очищается от нецифр.
- `updateCondition` (:73–131):
  1. версия: `version.value === '2'` → `normalizedOperators`, иначе `legacyOperators`;
  2. options поля без операторов для версии → `disabled+hidden`; если выбранное поле стало недоступно — выбрать первое доступное;
  3. операторы: доступны только из списка поля; невалидный текущий → первый допустимый;
  4. если допустим **один** оператор — скрыть `.condition-operator-row` и `.condition-operator-cell`;
  5. видимость значения: COUNTERPARTY/MERCHANT_COUNTERPARTY → пикер контрагента; MONEY_ACCOUNT → select счёта; иначе `value`, если оператор не valueless; `valueTo` — только DATE/AMOUNT + BETWEEN;
  6. скрытые контролы получают `disabled` (не отправляются) и **очищаются**; `valueTo` type=date для DATE, inputmode=decimal для AMOUNT.
- `changeValueControl` (:133–175): тег контрола значения меняется на лету: phrase-list операторы (ANY_PHRASE, NONE_PHRASES) → `<textarea rows=3 placeholder="По одной фразе на строку">` (переводы строк при первичной инициализации берутся из атрибута `value`); CARD_OPERATION → `<select class=form-select>` с опциями «Выберите вид операции» (''), «Покупка» (PURCHASE), «Возврат» (REFUND); иначе `<input>`: type=date для DATE, иначе text; placeholder по полю: CURRENCY «RUB», IMPORT_SOURCE «telegram или __MISSING__», IS_TRANSFER «true или false», DOCUMENT_TYPE «Платёжное поручение», MERCHANT_MCC «7372», MERCHANT_TERMINAL «Идентификатор ТУ», MERCHANT_NAME «Название из выписки»; inputmode numeric для INN/MCC/TERMINAL, decimal для AMOUNT.
- `renderSummary` (:177–203): группировка в порядке REQUIRED → ALTERNATIVE → EXCLUSION с заголовками «Все обязательные», «Хотя бы одна альтернатива», «Исключить при совпадении»; строка группы = `"{заголовок} · " + условия.join(' · ')`; условие = «{текст опции поля} {оператор lowercase; для INN — «равно»} {значение (текст выбранной опции или value, пробелы схлопнуты)} [до {valueTo}]». Одна `<div>` на непустую группу.
- `renumber`: бейдж = порядковый номер (1…), `aria-label="Условие N"`, кнопка удаления `aria-label="Удалить условие N"`.

Других Stimulus-контроллеров на форме нет; пикеры — vanilla JS: `data-cp-picker` (контрагент, поиск `/api/counterparties/search`), `data-pd-picker` (проект, Bootstrap modal с деревом), `data-dds-picker` (`assets/dds_tree_picker.js`, направление из `[name="cash_transaction_auto_rule[operationType]"]`).

### 2.5 Поток предпросмотр → подтверждение (`CashAutoRulePage::processForm`, :38–86)

1. Форма не отправлена/невалидна → render без preview (ошибки полей).
2. `categoryIssue` → ошибка на `cashflowCategory`, без preview.
3. `actorId` null → AccessDenied.
4. `intent=confirm` → `SaveCashTransactionAutoRuleAction::__invoke($draft, $original, $actorId, POST confirmation)` (`src/Cash/Application/AutoRule/SaveCashTransactionAutoRuleAction.php`:40). Успех → **redirect 302 на `index`** (без flash). `DomainException` → глобальная ошибка формы, рендер **без** preview и без кнопки подтверждения.
5. Иначе (preview): выборка `CashTransactionRepository::iterateForAutoRulePreview(company, today−6 мес, today)`, `CashAutoRulePreviewBuilder::forRule($draft, $tx, 200)`; `oppositeDirection` = тип INFLOW при статье 'out' или OUTFLOW при 'in' → alert-warning «Направление правила противоположно направлению статьи. Проверьте, что условия выделяют только нужные возвраты или сторно.»; `confirmation` = `CashAutoRuleConfirmation::issue($draft, $actorId, $original?->getRevision() ?? 0, $preview->activeVersions)`.

Подпись `confirmation` (`src/Cash/Application/Service/AutoRule/CashAutoRuleConfirmation.php`:37–55): формат `{revision}.{sha256 снимка}.{hmac}`; снимок = активные правила компании `{id: activeRevision}` + отпечаток привязок продавцов; HMAC по company, actor, **draftId**, `definitionHash()` черновика, снимку, направлению статьи. Verify: неверная подпись / несоответствие new|edit → «Форма изменилась или проверка не найдена. Повторите проверку.».
В транзакции сохранения (:64–117): блокировка дерева статей, `companies FOR UPDATE`, всех правил компании `FOR UPDATE`; **идемпотентность** — повтор того же токена (receipt = sha256(token) в `audit_log.diff.ruleConfirmation`) возвращает успех без записи; смена ревизии/набора активных правил/привязок/статьи → «Набор или версия правил изменились, привязки продавцов обновились либо статья ДДС больше не подходит. Повторите проверку.». Новое правило: `persist(recordUpdate)`; редактирование: `$original->approveDraft($draft)` (ревизия растёт только при изменении определения). Пишется `AuditLog UPDATE {ruleConfirmation, previewRevision}`.
`draftId` (hidden) нужен, чтобы при confirm новый черновик получил тот же UUID, что подписан при preview. Для edit draftId = id правила.

### 2.6 Блоки предпросмотра

`_rule_impact.html.twig` (параметры: preview, periodLabel, необязательный comparisonLabel):
- card «Что изменится после подтверждения»; текст «{comparisonLabel|default('Сравнение действующих правил с предложенной редакцией.')} Операций {periodLabel} — {preview.summary.scanned}. Раскройте число, чтобы посмотреть примеры.» (на форме periodLabel = «за последние шесть месяцев», на check — по умолчанию «за выбранный период»).
- `<dl>` исходов (ключи `preview.impact.metrics`): newCategory «Впервые получат статью», categoryIssue «Статья недоступна или не подходит по направлению», matched «Подходят под предложенные условия», oldOnly «Перестанут подходить под правило», excluded «Исключены условиями», SKIPPED_LOCKED_PERIOD «Пропущены из-за закрытого периода», SKIPPED_MANUAL_SPLIT «Пропущены из-за ручной разбивки».
- Таблица (caption visually-hidden «Различия по полям операции»): строки — `CashAutoRulePreviewImpact::FIELDS` (Статья, Проект, ЦФО, Контрагент), колонки «Сменится победившее правило» (`winner.{field}`), «Изменится итоговое значение» (`value.{field}`), «Появится конфликт» (`conflictAdded.{field}`), «Устранится конфликт» (`conflictRemoved.{field}`).
- Ячейка-счётчик (макрос): 0 → «0»; иначе `<details><summary>{count}</summary>` со списком до **5** примеров: ссылка `cash_transaction_show {id}` **target=_blank rel=noopener** «d.m.Y · {amount|vf_amount} {currency}», описание, `detail` (text-muted; например «Старое → Новое»).

`_rule_diagnostics.html.twig` (`preview.diagnostics`: contradictions, equivalent, overlaps, eligible, matched; section aria-labelledby `rule-diagnostics-title`):
- h3 «Диагностика условий»;
- contradictions → text-danger «Несовместимые условия в полях {через запятую}.»;
- equivalent → «Совпадающие определения» + список ссылок на `cash_transaction_auto_rule_check {id: peer.id}` (peer.name);
- eligible=0 → «В выбранной выборке нет допустимых операций.»; matched=0 → «За период совпадений нет среди {N} допустимых операций.»; иначе «Охват условий в выборке {matched} из {eligible} операций ({%, 1 знак} %).» + `<details>` «Пересечения с другими правилами»: правило (ссылка на check) · «{count} из {eligible} ({%} %)», вложенный список примеров `cash_transaction_show` «d.m.Y · {описание|'Операция без назначения платежа'}»;
- `impact.metrics.ranking_changed` → `<details>` «Проверка нового порядка выбора — {N} операций с отличиями», «Расчёт для сравнения. Используется действующий порядок выбора.», при `ranking_reviewed` — «При смене кандидата на статью совпадение с вердиктом финансиста. {current} по действующему порядку и {candidate} по новому. Проверено операций {N}.», при `ranking_conflict_changed` — «Состав конфликтов меняется в {N} операциях.», список примеров (дата-ссылка · detail).
Числа — `vf_number`.

### 2.7 Кто ещё использует типы форм

`rg CashTransactionAutoRuleType|CashTransactionAutoRuleConditionType`: только `CashAutoRuleNewController`:83, `CashAutoRuleEditController`:74 и сам `CashTransactionAutoRuleType`:128 (entry_type). Других потребителей (API, админка, тесты-юниты формы) нет. Шаблоны `_rule_impact` используются ещё в check.html.twig и merchant_aliases.html.twig; `_rule_diagnostics` — в check.html.twig.

---

## 3. Проверка правила — `cash_transaction_auto_rule_check`

Контроллер: `CashAutoRuleCheckController.php` (33–58). Шаблон: `check.html.twig`. title «Проверка правила — {name}». Права: ROLE_USER (без R). Только чтение.

Query: `dateFrom` (умолч. сегодня −6 мес), `dateTo` (сегодня), `limit` (200). Валидация `CashTransactionAutoRulePreviewFilter::fromStrings` (`src/Cash/Application/DTO/CashTransactionAutoRulePreviewFilter.php`): строгий `Y-m-d` («Укажите даты в формате ГГГГ-ММ-ДД.»), from ≤ to («Начальная дата не может быть позже конечной.»), период ≤366 дней («Период проверки не может превышать 366 дней.»), limit — цифры («Лимит должен быть целым положительным числом.»), затем зажим 10…200. Ошибка → **HTTP 400**, тот же шаблон, `alert-danger` с текстом, previewRows пусты, preview null, limit 200, даты — как введены.

Данные: `findTreeByCompany` (прогрев), кандидат = правило; если DISABLED — `editableDraft()->setMode(AUTOMATIC)` (проверка как если бы включено); `CashTransactionAutoRuleService::previewRule($candidate, iterateForAutoRulePreview(company, from, to), limit)` → `CashTransactionAutoRulePreviewResult` (`src/Cash/Application/DTO/CashTransactionAutoRulePreviewResult.php`: rows, summary, changesByField, byMonth, byCurrency, byCategory, byProject, byResponsibilityCenter, responsibilityCenterLabels, impact, diagnostics).

Экран:
- alerts: filterError; duplicateConditions → warning «Показан результат без повторяющихся условий. До подтверждения новой версии действует прежний порядок выбора правила.»; mode disabled → warning «Правило выключено. Доступен только предпросмотр.»; suggest → info «Правило предлагает статью. Назначение подтверждает финансист.».
- h2 «Совпадения по правилу: {name}», справа «Показано: {rows} (limit {limit})».
- GET-форма: «С даты» (date dateFrom), «По дату» (date dateTo), «Лимит» (number, min 10 max 200), «Обновить».
- если preview: `_rule_impact`, `_rule_diagnostics`; карточки `.auto-rule-preview-summary` с data-атрибутами `data-scanned/-matched/-would-change/-conflicts` (тесты!): «Проверено», «Совпало с правилом», «Будут изменения», «Без изменений», «Пропущено», «С конфликтами»; «Изменения по полям»: Статья/Проект/ЦФО/Контрагент (`changesByField`); 5 таблиц разбивки «По месяцам», «По валютам», «По итоговой статье», «По итоговому проекту», «По итоговому ЦФО» с колонками Группа | Совпало | Изменится | Конфликты | Пропущено, пусто — «Нет данных».
- Таблица строк: Дата | Счет | Сумма[, ₽ если все RUB] | Статья | Проект | ЦФО | Контрагент | Описание | План | Статус и правила | (кнопка). Строка `text-muted`, если skipReason или правило не победитель.
  - «План» (`.auto-rule-preview-plan`): по `row.plan.changes` — «**Статья:** {было|'Не задано'} → {станет}», аналогично Проект, ЦФО (через `responsibilityCenterLabels`, fallback id), Контрагент; нет изменений — «Без изменений»; `plan.categoryIssue` → «Статья пропущена. {текст}»; `plan.pairIssue` → «**{PAIR_…}:** {label}» (CONFLICT «Конфликт проекта или ЦФО: пара не будет изменена», INCOMPLETE «Для изменения требуются и проект, и ЦФО», UNAVAILABLE «Итоговая пара проекта и ЦФО недоступна»).
  - «Статус и правила»: skipReason → бейдж warning с `label()` («Удалённые операции нельзя изменять.», «Операции закрытого периода нельзя изменять.», «Операция входит в перевод между счетами.», «Операция разбита по статьям вручную — правило её не трогает.»); правило неактивно → «Правило выключено» (+ «Победитель: {name}»); победитель → success «Победитель» (+ при конфликте «Конфликтующие поля будут пропущены»); в конфликте → danger «Конфликт» + список «{name} ({priority})»; иначе при наличии победителя warning «Не применяется» + «Победитель: {name} ({priority})»; иначе secondary «Не применяется». Ниже по полям: «{Поле}: конфликт правил — {имена}» (text-danger) или «{Поле} — правило «{name}»».
  - кнопка «Просмотр» (btn-sm btn-info) → `cash_transaction_show {id}`.
  - пусто: «Совпадений нет» (colspan 11).
Пагинации нет (ограничение limit). Ссылок «назад» в шапке нет (нет page_header).

---

## 4. Качество версии правила — `cash_transaction_auto_rule_quality`

Контроллер: `CashAutoRuleQualityController.php` (32–55). Шаблоны: `quality.html.twig`, `_quality_operations.html.twig`. title «{metric.label} — {rule.name}».

Параметры: path `id` (UUID), `revision` (>0; больше текущей ревизии → 404), `metric` ∈ assigned|corrected|conflicts|confirmed|unknown|matched (enum `CashAutoRuleQualityMetric`); query `from`/`to` (`CashAutoRuleQualityPeriod`, неверные → 422), `page` (max 1).
Данные: `CashAutoRuleQualityQuery::summarize($companyId, [$id], $period)[$id][$revision]` (или нули); `operations($companyId, $id, $revision, $metric, $period, $page)` — Pagerfanta, **50** на страницу, строки `{id, occurred_at, description, amount, currency}`, порядок occurred_at DESC; `observedSince`: для conflicts — `observedSince`, для matched — `evaluationObservedSince`, иначе null; `canSearchExclusion` = metric corrected && revision текущая && `CashRulePhraseRefinement::target($rule)` не null (активное, тип не ANY, версия 2, ровно одно условие REQUIRED COUNTERPARTY EQUAL, есть статья).

Экран:
- page header «{rule.name} · версия {N}»; кнопки: «Найти исключение для правила» (только canSearchExclusion и W) → `cash_transaction_auto_rule_candidates {rule: id}#phrase-search`; «К правилам» → `index {from, to, status: 'all'}`.
- h2 `metric.label` (Назначенные операции / Исправленные человеком операции / Конфликты по статье / Подтверждённые операции / Операции с неоднозначной историей / Операции, совпавшие с правилом).
- «Период dd.mm.yyyy — dd.mm.yyyy.» + примечание: matched — «Учёт совпадений начнётся при первой обработке операции.» / «Совпадения учитываются с …»; conflicts — «Учёт конфликтов начнётся при первой обработке операции.»; прочие при observedSince и from < observedSince — «Конфликты учитываются с …».
- Табы-ссылки (list-inline) по всем 6 метрикам: «{shortLabel} · {count}» → та же страница с другой метрикой (+from/to), текущая `aria-current="page"`. shortLabel: Назначено, Исправлено, Конфликты, Подтверждено, История неясна, Совпадения.
- `<dl>`: «Проверенная точность» = `verifiedAccuracy` (confirmed/(corrected+confirmed), 1 знак, « %», или «—») · «проверено {checked}»; «Доля исправлений» = corrected/assigned (или «—»).
- `_quality_operations`: таблица «Дата операции» (ссылка `cash_transaction_show`) | «Назначение платежа» (или «—») | «Сумма» (`vf_money(vf_currency_digits(currency), currency)`); пусто «За этот период операций нет.»; пагинация с params `{from, to, id, revision, metric}`.

---

## 5. Качество автоправил компании — `cash_transaction_auto_rule_company_quality` и `cash_transaction_auto_rule_coverage_operations`

Контроллер: `CashAutoRuleCompanyQualityController.php` (30–65), один __invoke на оба маршрута. Шаблоны: `company_quality.html.twig`, `coverage_operations.html.twig`, `_quality_operations.html.twig`.

Общие query: `from`/`to` (`CashAutoRuleQualityPeriod`, умолчание — с 1-го числа месяца по сегодня; неверные → 422).

### 5.1 Отчёт (`/quality`), title «Качество автоправил ДДС»
Данные: `CashAutoRuleQualityQuery::coverage($companyId, $period)` (:256) → list `CashAutoRuleCoverage{currency, direction, eligible, covered, unattributed, observed, noMatch, categoryConflict, eligibleAmount, coveredAmount, countRate, amountRate, directionLabel}`; суммы observed/noMatch/categoryConflict по всем строкам; `evaluationObservedSince` (:341).
Экран:
- header «Качество автоправил ДДС», кнопка «К правилам» → `index {from, to}`.
- GET-форма (aria-label «Период отчёта»): «С» (date from), «По» (date to), «Показать».
- section «Покрытие по дате платежа» (`#coverage-title`): таблица «Валюта и направление | Допустимые операции | Статья от автоправила | Доля операций | Доля суммы | Источник неясен». Строки только с eligible>0: «{RUB} · {directionLabel}»; eligible — ссылка на coverage_operations `{from, to, currency, direction, metric: eligible}` + сумма; covered — то же с metric covered + сумма; countRate «{x,x} %»; amountRate или «—»; unattributed — ссылка metric unattributed. Пусто: «За этот период нет допустимых операций.».
- section «Расчёты за период» (`#evaluation-title`): если observedSince null или observed=0 — «За этот период нет данных о расчётах.»; иначе «Уникальные операции по каждому исходу за выбранный период. Наблюдение с dd.mm.yyyy.» и list-group: «Операции в наблюдении» (metric observed), «Без подходящего правила статьи» (no_match), «С конфликтом статьи» (category_conflict) — ссылки без currency/direction, число справа.

### 5.2 Операции покрытия (`/quality/operations/{metric}`), title = `metric.label`
Параметры: path `metric` ∈ eligible|covered|unattributed|observed|no_match|category_conflict; query `currency` (`^[A-Z]{3}$` или пусто), `direction` (INFLOW|OUTFLOW или пусто) — иначе **422 «Укажите валюту и направление из отчёта.»**; `page`.
Данные: `coverageOperations($companyId, $period, $metric, $page, $currency, $direction)` (:283), 50 на страницу.
Экран: header `metric.label` (Допустимые для категоризации операции / Операции с текущей статьёй от автоправила / Операции без однозначного источника статьи / Операции в наблюдении / Операции без подходящего правила статьи / Операции с конфликтом статьи), кнопка «К отчёту» → `company_quality {from, to}`; строка «Период dd.mm.yyyy — dd.mm.yyyy[ · {currency}]» (направление **не выводится**); `_quality_operations` с params `{from, to, metric, currency, direction}`.

---

## 6. Кандидаты правил — `cash_transaction_auto_rule_candidates`

Контроллер: `CashTransactionAutoRuleCandidateController.php` (45–91). Шаблоны: `candidates.html.twig`, `_candidate_evidence.html.twig`, `_candidate_dismiss.html.twig`, `_phrase_matches.html.twig`. title «Кандидаты автоправил ДДС». Права R; кнопки действий — только W.

Query: `search` (UUID задачи поиска фразы; непустой и не найден/не UUID → **404**); `rule` (UUID правила для поиска исключения; непустой и `CashRulePhraseRefinement::resolve` = null → **404**).

Данные:
- AI-бюджет: `AiTaskFacadeInterface::isEnabledForCompany` + `budgetFor` → `phraseAvailable` = бюджет есть и не превышен.
- `CashRuleCandidateDismissals::keys($companyId)` — отклонённые ключи (фильтруют все списки).
- `CashRuleCandidateCatalog::strict($companyId, $today, $dismissed)` → [candidates, strictTruncated]; `verified(...)` → `CashRuleHistoryReport{candidates, truncated, limitExceeded}`; `ai($companyId, $dismissed)` → [aiProposals, aiTruncated] (лимит AI_LIMIT=50).
- `CashRulePhraseQuery::searches($companyId)` — последние 30 поисков (`CashRulePhraseTarget`: counterpartyName, categoryName, exclusion, candidateKey, status, phrase, taskId); `review($companyId, $task)` → `CashRulePhraseReview{candidate, checking, prior, priorFrom, evidence, exclusion, sourceRuleChanged}`.
- `phraseTargets` (только если available): `CashTransactionAutoRuleCandidateQuery::phraseTargets($companyId, CashRulePhraseWindow::forBudget(today, min(budget.lookbackDays, 180)))`, ≤100.
- Константы `CashTransactionAutoRuleCandidateQuery`: PERIOD_DAYS 180, MIN_SAMPLES 5, MIN_DISTINCT_DATES 3, MAX_CANDIDATES 100; `CashCategorizationQuery::RULE_PROPOSAL_MIN_CONFIRMED`; `CashRuleHistoryCandidates::HISTORY_LIMIT`.

Экран (сверху вниз):
1. header «Кандидаты правил», pretitle «Автоправила ДДС», кнопка «К списку правил» → `index`.
2. h3 «Строгий поиск» + alert-info (role=status): «Из кандидата можно подготовить черновик и проверить его на операциях компании. Показаны совпадения со статьёй, подтверждённой пользователем в {5} и более операциях минимум за {3} разные даты, с согласованностью 100% за период dd.mm.yyyy–dd.mm.yyyy.»
   Таблица `.card.auto-rule-candidates[data-candidate-count]`, строки `tr.auto-rule-candidate`: Условие (`fieldLabel`) | Значение (`valueLabel`) | Тип операции (`operationTypeLabel`) | Предлагаемая статья | Подтверждения «{sampleCount} операций / {distinctDateCount} дат» | Примеры операций (ссылки `a.operation-example` на `cash_transaction_show`, d.m.Y) | действия (W): «Подготовить правило» → `new {candidate: key}`, «Отклонить» (форма dismiss). Пусто: «За выбранный период нет кандидатов, соответствующих безопасному порогу.». Усечение: футер «Показаны первые {100} кандидатов.».
3. section `#verified-candidates` «Кандидаты с проверкой на отдельном периоде»: «Точность рассчитана по совпавшим операциям с подтверждённой статьёй. Черновики открываются отключёнными.»
   - verifiedLimit → «Расширенный поиск рассчитан на выборку до {N} подтверждённых операций. Доступен строгий поиск выше.»;
   - карточки `article.verified-candidate` (col-lg-6): h4 «{valueLabel} → {categoryName}», «{evidence.reason} · {operationTypeLabel}», список доп. условий «{field.label} · {value}[–{valueTo}]», «{N} операций на {M} датах в периоде поиска», `_candidate_evidence`, `<details>` «Примеры из периода поиска» (ссылки-даты); футер (W): «Уточнить черновик» (если есть counterexamples) / «Подготовить черновик» → `new {candidate: key}`, «Отклонить»;
   - усечение «Показаны первые {100} кандидатов.»; пусто «За этот период подходящих кандидатов нет.».
4. h3 `#phrase-search` «Фразы в назначениях платежей»:
   - если `refinement` && available && W: POST-форма → `phrase_request`: hidden `_token` (`cash_rule_phrase_{companyId}`), `target` = «{counterpartyId}/{INFLOW|OUTFLOW}/{categoryId}», `rule`, `revision`; текст «Исправления правила «{ruleName}», версия {N}»; кнопка «Найти фразу для исключения» (`name=purpose value=exclusion`);
   - если available && phraseTargets && W: POST-форма: label «Контрагент и статья, подтверждённая финансистом», `select#phrase-target name=target required` с опциями «{counterpartyName} · Приток|Отток · {categoryName}», кнопка «Найти повторяющуюся фразу с ИИ»;
   - иначе !available → «Поиск фраз недоступен по настройкам или бюджету компании.»; !phraseTargets → «Для поиска нужны хотя бы два подтверждённых платежа одного контрагента по одной статье.» (при available, но без W — ничего);
   - список поисков (list-group): «{контрагент} · {статья} · [Исключение · ]{статус}», статус: candidateKey отклонён → «Отклонено»; ready → ссылка «Проверить «{phrase}»» → `candidates {search: taskId}#phrase-review`; pending «В очереди»; sending «Отправляется»; retryable «Не отправлено. Повторите поиск с теми же условиями.»; delayed «Ответ задерживается. Повторите поиск с теми же условиями.»; insufficient «Недостаточно данных»; прочее «Поиск завершился ошибкой. Можно повторить запрос.».
   - `#phrase-review` (если `?search`): h4 «Проверка исключения» / «Совпадения на подтверждённых платежах»; отклонён → «Это предложение отклонено.»; иначе evidence (`_candidate_evidence`) или «Проверка по общей истории подтверждений.»; `_phrase_matches` по `checking`; при `prior` — `<details id="phrase-history" open>` «До проверочного периода (priorFrom–evidence.trainingTo)» + `_phrase_matches`; действия (W, есть candidate): при `sourceRuleId` — «Уточнить правило с исключением» → `edit {id: sourceRuleId, exclusion: selectedSearch}`, иначе «Подготовить правило по фразе» → `new {candidate: selectedSearch}`; «Отклонить» (с hidden `search`). Без candidate: `sourceRuleChanged` → «Редакция правила изменилась. Откройте исправления текущей редакции.», иначе «В исходной выборке осталось недостаточно подтверждений для черновика.».
5. h3 «Предложения ИИ» + «Контрагент, по которому ИИ подсказывал статью, а люди подтвердили её в {N} и более операциях без единого отказа. Правило создаётся только после проверки и сохранения формы.»
   Таблица `.auto-rule-ai-proposals[data-proposal-count]`, строки `tr.auto-rule-ai-proposal`: Контрагент | Тип операции (`directionLabel`) | Статья | Подтверждено «{N} операций» | Ждут подсказки (`pending`) | действия (W): «Создать правило» (btn-primary) → `new {fromTransaction: sampleTransactionId}`, «Отклонить». Пусто «Повторяющихся подтверждённых подсказок пока нет.». Усечение «Показаны первые {count} кандидатов.».

`_candidate_evidence`: «Поиск dd.mm.yyyy–dd.mm.yyyy», «Проверка dd.mm.yyyy–dd.mm.yyyy»; matches>0 → «{correct} из {matches} с целевой статьёй **({accuracy, 1 знак, запятая}%)**» (тест: «23 из 24 с целевой статьёй (95,8%)»); counterexamples → `<details>` «Операции с другой статьёй ({N})»: «{статья} · {кол-во}», примеры «дата-ссылка · статья», при N>1 «Проверьте, поможет ли уточнение условия, отдельное правило или исключение.»; иначе «В проверочном периоде совпадений среди подтверждённых операций нет.».
`_phrase_matches`: группы `matches.examples`: target «Выбрана предлагаемая статья», other «Человек выбрал другую статью» (всегда), excludedTarget «Исключение отсечёт операцию целевой статьи», excludedOther «Исключение отсечёт операцию другой статьи» (только exclusion); строка «{label} — {count}», список «дата-ссылка · статья · описание».

---

## 7. Отклонение кандидата — `cash_transaction_auto_rule_candidate_dismiss` (POST)

Контроллер: `CashAutoRuleCandidateDismissController.php`. Форма `_candidate_dismiss.html.twig`: hidden `_token` (CSRF id `cash_rule_candidate_dismiss_{companyId}`), `key`, опц. `search`; кнопка «Отклонить» (btn-sm btn-outline-secondary).
- Неверный CSRF → 403. `key` не `^[0-9a-f]{64}$` → 404.
- Уже отклонён → без проверок (идемпотентно). Иначе проверка, что кандидат существует: `CashRuleCandidateDraft::find(companyId, search ?: key)` с `key()` == key, либо (без search) ключ среди `catalog->ai(...)`; нет → 404. `CashRuleCandidateDismissals::dismiss($companyId, $key, $actorId)`.
- flash success «Кандидат отклонён.», **303** на `candidates` (без якоря/параметров).

## 8. Запрос поиска фразы — `cash_transaction_auto_rule_phrase_request` (POST)

Контроллер: `CashAutoRulePhraseRequestController.php`. POST: `_token` (CSRF `cash_rule_phrase_{companyId}`, неверный → 403), `target` «uuid/INFLOW|OUTFLOW/uuid» (иначе 404), `purpose` (`exclusion` → режим исключения), `rule`, `revision` (int).
Action: `RequestCashRulePhraseAction::__invoke(companyId, userId, counterparty, direction, category, exclusion, rule, revision)` (`src/Cash/Application/AutoRule/RequestCashRulePhraseAction.php`:30) — идемпотентно по `request_key` (sha256 от примеров/scope), `INSERT … ON CONFLICT DO NOTHING`.
Flash по статусу: ready (success) «Фраза уже найдена. Проверьте её на платежах.»; insufficient (warning) «По этим примерам устойчивой фразы не найдено.»; sending (success) «Запрос уже отправляется.»; pending (success) «Поиск в очереди. Результат появится в списке после обработки.»; прочее (warning) «Не удалось отправить запрос. Поиск можно повторить.». DomainException → warning с текстом: «Поиск фраз недоступен по настройкам или бюджету компании.», «Для поиска исключения откройте исправленные операции текущей редакции правила.», «Недостаточно подтверждённых операций с назначением.».
Редирект **302** на `candidates` (без `#phrase-search`, без `rule`).

---

## 9. Продавцы в выписках — `cash_merchant_aliases`

Контроллер: `CashMerchantAliasController.php` (44–155). Шаблон: `merchant_aliases.html.twig` (title/header «Продавцы в выписках», кнопка «Автоправила ДДС» → `index`). Права R; POST → W. Контейнер `[data-merchant-aliases]`.

GET `?transaction=<uuid>`: `CashTransactionRepository::findActiveByIdsAndCompanyId` → `cardPayment['merchant']` подставляется в поле; не найдена → **404 «Операция не найдена.»**. `?page` — страница списка.

Форма (строится в контроллере, `createFormBuilder`, имя `form`, action = `cash_merchant_aliases` **без query**, CSRF id `cash_merchant_alias_link`, поле `form[_token]`), показывается только при W:
- текст «Привязка помогает автоправилам определить продавца при расчёте. Она применяется к операциям без явного контрагента.»;
- `form[merchant]` TextType «Название продавца в выписке», maxlength 160, NotBlank + Length ≤160;
- `form[counterparty]` CounterpartyPickerType (`browse: true`, required, NotBlank «Выберите контрагента.», search `/api/counterparties/search`, value_type id);
- кнопки «Проверить влияние» (`intent=preview`, outline-primary), «Привязать» (`intent=link`, primary).
Обработка:
- `intent=link` → `ChangeCashMerchantAliasAction::__invoke($companyId, $merchant, $counterpartyId, true)` → flash success «Название привязано.», 302 на `cash_merchant_aliases`. **Без** обязательного предпросмотра и подписи.
- `intent=preview` (или без intent): проверка «Укажите название продавца и действующего контрагента.»; кандидаты = `CashMerchantAliases::candidates(companyId, merchant)` + выбранный контрагент.
- Ошибки Action: «Укажите вариант названия до 160 символов и контрагента.», «Выберите действующего контрагента этой компании.» → ошибка формы.

Форма снятия (в каждой строке таблицы при W, `form[data-merchant-unlink]`): hidden `_token` (CSRF `cash_merchant_alias_unlink`; неверный → **403 «Недействительный токен формы.»**), `merchant` (display_name), `counterparty` (id); кнопки «Проверить снятие» (`unlinkIntent=preview`), «Снять привязку» (`unlinkIntent=unlink`, outline-danger).
- unlink → Action с `link=false` → success «Привязка снята.» / warning с текстом DomainException → 302 на `cash_merchant_aliases`.
- preview → кандидаты без снимаемого контрагента.

Предпросмотр (обе ветки): выборка `iterateForAutoRulePreview(company, today−6 мес, today)`, `CashAutoRulePreviewBuilder::forMerchantAlias($company, $sample, $merchant, $candidates)`. Блок `[data-merchant-impact]`: если `candidateCount > 1` — alert-warning «У названия несколько действующих привязок. Автоправила по распознанному продавцу пропустят такие операции.»; `_rule_impact` c periodLabel «с этим названием в выборке» и comparisonLabel «Сравнение расчёта до и после изменения привязки. В выборке до 50 совпадений среди последних 2 000 операций за шесть месяцев.».

Список: `CashMerchantAliasRepository::listForCompany($companyId)` (все строки, `normalized_name, display_name, counterparty_id`, ORDER BY normalized_name) → Pagerfanta ArrayAdapter, **25** на страницу, out-of-range нормализуется. Метки контрагентов — `CounterpartyFacade::getLabelsByIds`; `activeCounts[normalized_name]` = `count(candidates(display_name))`.
Пусто: «Привязок пока нет.». Таблица: Название в выписке | Контрагент (метка или «Контрагент недоступен») | Распознавание («Неоднозначно» text-warning при >1, «Одна действующая привязка», «Нет действующих привязок») | Действия (только W). Пагинация в футере.

Побочный эффект: изменение привязки меняет отпечаток в `CashAutoRuleConfirmation::snapshotHash` → ранее выданные подписи формы правила становятся недействительными («Повторите проверку.» — проверяется тестом).

---

## 10. Отключение / удаление / включение (POST)

| Маршрут | CSRF id (`_token`) | Действие | Неверный токен | Ответ |
|---|---|---|---|---|
| disable | `'disable' ~ id` | `DisableCashTransactionAutoRuleAction::__invoke($rule, $actorId)` → `$rule->disable()`, flush только при изменении (повтор — без изменений, ревизия сохраняется) | молча ничего | 302 → `index` (без flash) |
| delete | `'delete' ~ id` | `DeleteCashTransactionAutoRuleAction::__invoke($rule, $actorId)`: AuditLog DELETE {name, priority, isActive, mode, cashflowCategoryId, conditionCount}, remove (условия каскадом), flush | молча ничего | 302 → `index` (без flash) |
| enable | `'enable' ~ id` | **ничего не меняет** | — | валидный → 302 на `edit {id}`; иначе → `index` |

Чужое/несуществующее правило → 404. Токен отключения не годится для удаления (отдельный id). Маршрут `enable` в шаблонах не используется (оставлен для закладок/старых форм; в UI — ссылка «Проверить и включить» на edit). Редирект на index теряет текущие фильтры/страницу.

---

## 11. JS/Bootstrap-поведения по страницам

| Страница | Поведение |
|---|---|
| index | Bootstrap dropdown меню строки (`position-static`, у последней строки `dropup`); 2 modal на строку (`#disable-modal-{id}`, `#delete-modal-{id}`); offcanvas `#auto-rule-filters-offcanvas`; dds-tree-picker (`assets/dds_tree_picker.js`) в фильтре статьи с hidden includeChildren |
| new/edit | Stimulus `auto-rule-conditions`; dds-tree-picker статьи с фильтром по `operationType`; counterparty picker (`data-cp-picker`, поиск по API) — в правиле и в каждой строке условия (в т.ч. в добавленных из прототипа — инициализация динамических строк обеспечивается `assets/legacy-app.js`/пикером, проверить при переносе); project-direction picker (Bootstrap modal); `<details>` в impact/diagnostics |
| check | `<details>` в impact/diagnostics; без JS-контроллеров |
| quality, company_quality, coverage_operations | без JS |
| candidates | `<details>` (примеры, контрпримеры, `#phrase-history` open); якоря `#phrase-search`, `#phrase-review`, `#verified-candidates` |
| merchant_aliases | counterparty picker с `browse`; `<details>` в impact |
| все | flash-тосты (`partials/_flash.html.twig`, автоскрытие 5 с) |

---

## 12. Тесты, завязанные на HTML/маршруты (`site/tests/`)

e2e (Playwright и пр.) по разделу нет: `rg 'cash-transaction-auto-rules'` в `site/e2e`, `e2e`, `apps/*/e2e` — пусто.

| Файл | Что проверяет (селекторы/тексты) |
|---|---|
| `Functional/Cash/Controller/CashTransactionAutoRuleActionsMenuTest.php` | `td .dropdown-menu .dropdown-item` (4 пункта, href check/edit), `#disable-modal-{id}`, `#delete-modal-{id} form[action]`, ссылка «Проверить и включить» → edit, POST enable → редирект на edit без включения, кнопки «Проверить»/«Подтвердить и включить», удаление с аудитом, отключение, токен disable не подходит delete, чужое правило 404, `?status=disabled` |
| `.../CashTransactionAutoRuleSearchTest.php` | поиск `q` (имя, значение условия, контрагент, регистр, `_`/`%`), `a[aria-label="Назначенные операции, версия 1"]` → quality (`.page-title`, `a[href*="from=…"]`), тексты «Учёт конфликтов начнётся…»/«Конфликты учитываются с …», «Качество» → `#coverage-title`/`#evaluation-title`, `a[href*="/quality/operations/eligible"]`, `.card-footer .vf-pager-caption` «Показано с 1 по 1 из 1», `#auto-rule-filters-offcanvas form` сохраняет q, статус по умолчанию, `[data-dds-picker]` + `input[name=includeChildren]`, точный список `thead th`, текст строки условий, `[title]` у контрагента, число запросов не растёт, пагинация по 50 (`.auto-rule-table__name`) |
| `.../CashTransactionAutoRuleFormTest.php` | `[data-auto-rule-condition].condition-row`, `.condition-field-row`, `.condition-group-row select`, `.condition-operator-cell .condition-operator-row`, `.condition-value-cell .condition-value-row/-value-to-row/-counterparty-row`, `[data-remove-condition]`, `.condition-head`, `[data-auto-rule-conditions-prototype-value]`, `[data-auto-rule-conditions-target="summary"]`, `select[name="cash_transaction_auto_rule[comparisonVersion]"]` (1 у старого, 2 у нового), нет UPDATE в action у нового, «Подтвердить и сохранить»/«…включить», «Предлагать статью» в `.auto-rule-list`, пустое имя/статья — ошибки, а не 500, группы статьи disabled, placeholder «Выберите статью», хинт «Для сторно», предупреждение о противоположном направлении, «Выберите статью ДДС без вложенных статей», дубли условий («Повторяются условия», «без повторяющихся условий», «Условие повторяется»), отсутствие `button[value="confirm"]` при ошибке |
| `.../CashTransactionAutoRuleEditControllerTest.php` | опции `select[name="cash_transaction_auto_rule[responsibilityCenterId]"]`, ошибка пары, `[projectDirection] option[selected]`, «Краснодар [CFO_SOUTH]» в таблице списка, ревизия меняется только при изменении определения (`[conditions][0][moneyAccount]`), «Повторите проверку», «Набор или версия правил изменились» |
| `.../CashTransactionAutoRuleCreateFromTransactionTest.php` | `/new?fromTransaction=` предзаполнение, «Проверить» → «Подтвердить и включить» → redirect index (и повтор — тоже redirect, идемпотентность), карточка источника после невалидного POST, «Выберите контрагента.», одна строка условия, чужая операция 404 |
| `.../CashTransactionAutoRuleCheckControllerTest.php` | `.auto-rule-preview-summary[data-scanned][data-matched][data-would-change][data-conflicts]`, `.auto-rule-preview-plan` (кол-во = limit, «Статья: Не задано → Аренда», «Проект: …», «ЦФО: …»), «По итоговому ЦФО», нет «PAIR_», невалидная дата → 400 + `.alert.alert-danger`, изоляция компании |
| `.../CashTransactionAutoRuleCandidateControllerTest.php` | `#verified-candidates` (точность «23 из 24 … (95,8%)», ссылки контрпримеров, «Отклонить»), «Поиск фраз недоступен», `select[name$="[mode]"] option[value="disabled"][selected]` для verified/`automatic` для strict, 403/404, `.auto-rule-candidates[data-candidate-count]`, `.auto-rule-candidate`, `a.operation-example`, «5 операций / 5 дат», предзаполнение MONEY_ACCOUNT, `.auto-rule-ai-proposals[data-proposal-count]`, `.auto-rule-ai-proposal` («3 операций», ссылка с `fromTransaction=`), отклонение → 303 на candidates, `#phrase-target`, «Найти повторяющуюся фразу с ИИ», «Ответ задерживается», `#phrase-review`, `#phrase-history` |
| `.../CashMerchantAliasControllerTest.php` | `[data-merchant-aliases]`, `input[name="form[merchant]"]` из `?transaction=`, «Проверить влияние», `[data-merchant-impact]`, «Привязать», устаревшая подпись правила → «Повторите проверку.», `[data-merchant-unlink]`, «Проверить снятие», «Снять привязку», 403 без W/токена |
| `Functional/Finance/SoftDeleteExclusionRegressionTest.php` (:115–172) | `/{id}/check` не показывает мягко удалённые операции |
| `Functional/Cash/Controller/CashTransactionAutoRuleApplyControllerTest.php` | смежная страница apply (не раздел) |
| `Functional/Cash/Controller/CashTransactionPageShellTest.php` (:84), `Functional/Cash/Api/CashTransactionActionsApiTest.php` | API `/api/cash/transactions/{id}/auto-rule` и удалённые маршруты match/apply — HTML раздела не трогают |
| `Integration/Cash/Application/CashAutoRuleConfirmationConcurrencyTest.php`, `CashAutoRuleSuggestionTest.php`, `Integration/Cash/Entity/Transaction/CashTransactionAutoRuleConditionTest.php`, `Integration/Cash/Command/AssignGeneralCfoToCashAutoRulesCommandTest.php` | доменная логика/конкуренция подтверждения; от HTML не зависят, но фиксируют контракт подписи/ревизий |

При переводе на React все Functional-тесты на crawler (selectButton/selectLink/filter) потребуют переписывания на API + e2e; сохранить их проверки как чек-лист приёмки.

---

## 13. Входящие ссылки на раздел

| Откуда | Куда | Параметры |
|---|---|---|
| `templates/partials/_sidebar.html.twig`:222 (меню «Справочники»), :232 (подсветка открытого меню при `current_route == 'cash_transaction_auto_rule_index'` — только index!) | `cash_transaction_auto_rule_index` | — |
| `templates/cash/category_review/index.html.twig`:208 («Создать правило» в меню строки проверки статей) | `cash_transaction_auto_rule_new` | `fromTransaction: row.transactionId` |
| `assets/react/modules/cash/features/transactions-list/transactions.api.ts`:21 (`ROUTES.newRuleFrom`), используется в `TransactionRow.tsx`:124 (пункт меню операции) | `/cash-transaction-auto-rules/new?fromTransaction={id}` | хардкод URL |
| `assets/react/modules/cash/features/transactions-list/AutoRuleExplanation.tsx`:114 («Привязки названия», при наличии merchant в карточке) | `/cash-transaction-auto-rules/merchant-aliases?transaction={id}` | хардкод URL |
| Внутри раздела | см. §1–9: index↔quality/company_quality/candidates/merchant_aliases/new/edit/check; quality → candidates `{rule}#phrase-search`, index `{from,to,status:all}`; company_quality → coverage_operations `{from,to,currency,direction,metric}`, index `{from,to}`; candidates → new `{candidate}` / `{fromTransaction}`, edit `{id, exclusion}`, candidates `{search}#phrase-review`; diagnostics → check `{id}` | |
| Исходящие из раздела наружу | `cash_transaction_show {id}` (impact — в новой вкладке; check, quality, candidates, diagnostics — в той же), `app_home_index` (крошки) | |

Документация, где упомянуты URL: `ARCHITECTURE.md`:1316, :1324; `docs/tasks/cash-controller-remediation/routes-baseline.json` (снимок маршрутов); `docs/tasks/cash-category-review/plan.md`:44. Внешних (Telegram, письма, MCP) ссылок не найдено.

---

## 14. Риски перевода (что легко потерять)

1. **Подпись подтверждения.** `confirmation` и `draftId` выдаются только после preview и привязаны к actor, draftId, `definitionHash` черновика, ревизии оригинала, набору активных правил и привязкам продавцов. Любое изменение формы после «Проверить» обязано скрывать «Подтвердить…» до нового preview; новый правил draftId должен передаваться при confirm, иначе подпись не сойдётся. Повтор confirm тем же токеном — успех (идемпотентность), не ошибка.
2. **Ошибка confirm сбрасывает preview** (рендер без impact и без кнопки) — в React не оставлять старый preview активным.
3. **Edit отключённого правила подставляет mode=automatic**; «Подтвердить и включить» включает его. Кандидаты с evidence/conditions — mode=disabled. Подпись кнопки зависит от выбранного режима (automatic ↔ «включить», иначе «сохранить»).
4. **Query сохраняется в action формы**: new с `?fromTransaction` (карточка источника при повторном рендере) и edit с `?exclusion` (явный action). На POST с `intent=confirm` исключение повторно не добавляется.
5. **Матрица field×operator по версии сравнения**, автоподмена недоступного поля/оператора, скрытие колонки оператора при единственном варианте, очистка и `disabled` скрытых значений, textarea для фраз (сохранение переводов строк), select PURCHASE/REFUND для CARD_OPERATION, date/decimal/numeric инпуты, фильтр цифр для ИНН, placeholders.
6. **Summary условий и aria-live** («Условие добавлено.»/«Условие удалено.»), перенумерация и aria-label «Условие N»/«Удалить условие N»; мобильные метки полей.
7. **Пикер статьи**: группы недоступны (кроме сохранённого значения-группы — его надо показать и не «потерять» при submit), фильтр по направлению с «Показать все», пустой placeholder «Выберите статью» (без молчаливого выбора первой). Архивный ЦФО с пометкой « — архив, только сохранение», архивный контрагент через keep_id. Проекты-группы disabled.
8. **422 на неверных `from`/`to`** на index/quality/company_quality (вся страница), **400** с формой на check, **422** «Укажите валюту и направление из отчёта.» на coverage_operations. Фильтр статуса по умолчанию «active», «Показать все правила» → `status=all` (не сброс), «Сбросить» → без параметров.
9. **Права**: index и check сейчас без FINANCE_READ; кнопки на index видны без W. Решить осознанно, не ужесточать/ослаблять молча. W-гейты в candidates/quality/merchant_aliases.
10. **CSRF-идентификаторы** разные для disable/delete/enable (`'disable'~id` и т.д.), dismiss/phrase — с companyId, merchant link/unlink — отдельные; общий `submit` для формы правила. При переходе на JSON-API нужна эквивалентная защита.
11. **Списки метрик по всем ревизиям** в каждой ячейке index с `aria-label`; нулевая строка текущей ревизии; ссылки несут from/to. На quality «К правилам» добавляет `status=all`.
12. **Тексты-подсказки ruleUsage, categoryIssue, duplicateConditions, legacy UPDATE, observedSince** — легко выпасть при переносе строки таблицы. Формат условий в строке (даты d.m.Y только для валидного Y-m-d, «X до Y», ИНН «=», «Без условий»).
13. **Порядок списка по createdAt**, а не priority; страница за пределами — прижимается к последней (index), нормализуется (aliases).
14. **Редиректы и коды**: dismiss — 303, phrase — 302 без якоря, disable/delete без flash и без сохранения фильтров; enable не включает, а ведёт на edit; save → index без flash.
15. **Ссылки примеров в impact открываются в новой вкладке** (`target=_blank`), в остальных местах — нет. Примеров максимум 5 на исход.
16. **Data-атрибуты для тестов** (`data-scanned`…, `data-candidate-count`, `data-proposal-count`, `data-merchant-*`, `.auto-rule-preview-plan`, `#phrase-review` и др.) — либо сохранить в React, либо переписать тесты.
17. **Привязка продавца без предпросмотра** (кнопка «Привязать» доступна сразу) и инвалидация подписей правил после неё; alert о >1 действующих привязках.
18. Хардкод URL в React-модуле операций (`transactions.api.ts`, `AutoRuleExplanation.tsx`) и `_sidebar` (подсветка только по `cash_transaction_auto_rule_index`) — при смене маршрутов SPA обновить.
19. Тяжёлые вычисления (preview на 6 мес/200 строк, quality CTE) сейчас синхронны в GET/POST; при переносе в API сохранить лимиты (200, 50, 25, 100, 30 поисков) и N+1-защиту (`loadListDetails`).

# Опись справочников и мест выбора

Снята с `master` `91b7e52a`, 02.01.2027. «Где»: **1** — `reference-picker`, **2** — `reference-picker-modules`, **—** — не меняем. Перед началом сверить с кодом: новое место добавить, исчезнувшее вычеркнуть.

## Деревья

| Справочник | Уровни | Что можно выбрать в записи | Источник правила |
|---|---|---|---|
| Статьи ДДС, `CashflowCategory` | до 5 | действующая без вложенных, кроме «Нераспределено» | `CashTransactionService`, `SaveCashTransactionSplitsAction` |
| Статьи ОПиУ, `PLCategory` | до 5 | `type = LEAF_INPUT`; в сделках и зарплате ещё `isVisible` | `DealPlanning`, `PayrollQuery`, `BudgetLinesWriter`; в документах проверки нет |
| Статьи баланса, `BalanceCategory` | до 4 | конечная (`kind = article`), не в архиве | `BalanceStructureService` |
| Счета учёта, `BalanceAccount` | на статье баланса | действующий счёт | сервисы документа и проводок |
| Проекты, `ProjectDirection` | без предела | операции, документы, правила — без вложенных; бюджет, сделки, зарплата — любой в разрешённой паре с ЦФО | `AssignCashTransactionsAction`, `getActivePairs` |
| Эталон статей группы | до 5 | свободный код эталона | `CashflowGroupChartPlan.freeCodes` |

Группы категорий площадок (`CategoryGroup`, `OzonAccrualTypeGroup`) — админка и легаси, не меняем. `TreePicker` в `apps/packages/ds` — отдельная система.

## Списки

Контрагенты, счета и кассы, ЦФО, типы расходов сделки, товары и SKU, категории и метки листингов, участники и сотрудники, компании. Категории листингов плоские, хотя называются категориями.

## Места на React

| Модуль | Место | Справочник | Сейчас | Настройка | Где |
|---|---|---|---|---|---|
| cash | `operation/OperationFields` | статья, проект, контрагент | общее поле | запись | 1 |
| cash | `operation/OperationFields` | счёт, ЦФО | `select` | запись; ЦФО — по проекту | 1 |
| cash | `operation/SplitsPage` | статья | общее поле | ячейка | 1 |
| cash | `transfer/TransferFields` | счёт ×2 | `select` | запись, только действующие | 1 |
| cash | `transactions-list/FilterBar` | счёт, статья, контрагент | пилюли | фильтр; статья — с группами | 1 |
| cash | `transactions-list/AssignmentControls` | статья, контрагент, проект с ЦФО | окна | ячейка | 1 |
| cash | `assignment-queue/CategoryPanel` | статья | открытая панель | то же дерево без окна | 1 |
| cash | `category-review/Decision` | статья | окно | ячейка | 1 |
| cash | `payment-calendar/PlanForm` | статья, контрагент, счёт | окна, `select` | запись | 1 |
| cash | `auto-rules/form` | статья, контрагент, проект, ЦФО, счёт | поля, `select` | запись | 1 |
| cash | `auto-rules/list` | статья | пилюля | фильтр с группами | 1 |
| cash | `auto-rules/aliases` | контрагент | окно | запись | 1 |
| cash | `cashflow-categories/CategoryFields` | «Входит в»; статья ОПиУ | дерево; `select` с «—» | группа; запись | 1 |
| cash | `cashflow-categories/GroupChartPage` | эталон группы | `select` | запись, путь второй строкой | 1 |
| cash | `import/UploadPages` | счёт | `select` | запись | 1 |
| cash | `operations-pages/RunForm` | счета, правила | списки | несколько | 1 |
| finance | `document/HeaderFields`, `OperationRow` | контрагент, проект, статья, ЦФО | поля, `select` | запись, ячейка | 1 |
| finance | `documents-list/FilterBar` | статья, контрагент, проект, ЦФО | пилюли | фильтр | 1 |
| finance | `pl-categories/CategoryFields` | «Входит в» | `select` с «—» | группа | 1 |
| finance | `pl-categories/TemplateMappingPage` | статья-кандидат | `select` | запись, путь | 1 |
| finance | `cashflow-report/CashflowView` | проекты и ЦФО | галочки | несколько | 1 |
| balance | `common/AccountPicker`: документ, остаток, проводки, правила, исключения | счёт учёта | своё окно, 440 px | дерево, остаток, «Подходят по шаблону» | 2 |
| balance | `accounts/AccountDialog` | статья баланса | `select` | запись | 2 |
| balance | `structure/ArticleModal` | «Входит в» | `select` без пути | группа | 2 |
| balance | `cash/ExceptionDialog`, `journal/JournalFilterBar`, `card/CardView` | контрагент, счёт | поля, пилюли | запись, фильтр | 2 |
| deals | `deal-form`, `deal-card` | контрагент, проект, ЦФО, ответственный, товар | своё окно, `select` | запись | 2 |
| deals | `deal-form/Charges`, `charge-type-form` | тип расхода, статья ОПиУ | `select` без групп | запись | 2 |
| deals | `deals-list` | клиент, тип | пилюли | фильтр | 2 |
| payroll | `Allocation`, `PayrollView` | статья ОПиУ, проект, ЦФО, сотрудник | `select` | запись, ячейка | 2 |
| budget | `BudgetSlicePills` | проект, ЦФО | своё меню, проекты без вложенности | фильтр | 2 |
| budget | `plan-fact/PlanFactPicker` | проекты, ЦФО | своё окно | несколько | 2 |
| budget | `BudgetFillDialog`, `BudgetRulePanel` | статья; строка-основа | `select` с пробелами | запись; **любая** денежная строка | 2 |
| onec | `BankAccountsCard`, фильтры документов | счёт, организация | `select`, пилюли | ячейка, фильтр | 2 |
| company | `counterparties`, `partners` | исполнитель, компания | `select` | запись | 2 |
| marketplace-* | SKU, товары, категории, метки | товар | три своих окна | несколько | 2 |

**Остаются обычным списком или переключателем:** валюта, месяц, год, статус, вид, направление, маркетплейс, ставка, режим, число строк на странице.

## Места на Twig — позже, при переводе своих экранов

`loan/form` (статьи ОПиУ, «— —», проверки типа нет), `settlement/*` (контрагент), `company` — проекты ЦФО и «Входит в» проекта, `bank_sync`, `moy_sklad/stores`, `report/transactions_*`, настройки сопоставления `marketplace/*`.

## Сверка всех 14 строк с очередью «2»

| Строки в порядке таблицы | Результат |
|---|---|
| 1–4, Balance | #3418, [Stage 1](../reference-picker-modules/stages/stage-1.md). Окна счетов, статей и родителя, исключения, журнал и карточка переведены. |
| 5–7, Deals | #3418, [Stage 2](../reference-picker-modules/stages/stage-2.md). Формы, расходы и клиент переведены. В форме сделки нет справочника товаров. Тип сделки остаётся перечислением. |
| 8, Payroll | #3418, Stage 2 и дополнение 6–7. Статья, проект, ЦФО и сотрудник переведены. |
| 9–11, Budget | #3418, [Stage 3](../reference-picker-modules/stages/stage-3.md). Разрез, план-факт, заполнение и правила переведены. Для основы по-прежнему доступны все денежные строки. |
| 12, 1С | #3420. BankAccountsCard, организации в карточке и подключение в документах. В документах организация входит в ключ счёта, самостоятельного фильтра организаций не было. Выбор видимых организаций не меняет разрешений загрузки. |
| 13, Company | #3420. Исполнитель и обе стороны передачи в partners. В counterparties есть строка поиска и тип контрагента из перечисления. Поля выбора записи там нет. Переключение компании исключено владельцем. |
| 14, Marketplace | #3420. SKU, метки плана и аналитики, кабинет, категории и метки экономики. В самовыкупе один товар, при правке он фиксирован. |

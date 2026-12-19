# Единый выбор периода

Phase 0. База c36adca47. Baseline npm run test:unit — 329/329.
Инвентаризация по JSX/JS, импортам пресетов, полям date/month и Vite-островам.

| Страница | Компонент / даты |
|---|---|
| Операции ДДС | PeriodFilter compact, dateFrom/dateTo, необязательный |
| Документы ОПиУ (все вкладки) | PeriodFilter, dateFrom/dateTo, необязательный |
| Правила ДДС | PeriodFilter, from/to |
| Unit, Unit Extended | PeriodFilter, from/to или dateFrom/dateTo |
| Экономика SKU | PeriodFilter layout, from/to |
| Отчёт ОПиУ | PlReportFilterBar, серверные пресеты полных месяцев, from/to |
| Проверка правила ДДС | CheckForm, dateFrom/dateTo + limit |
| Качество автоправил | PeriodForm, from/to |
| Эффективность рекламы | AdEfficiencyPage, periodFrom/periodTo |
| Карта покрытия | PeriodPicker date-range, полные текущие месяцы по умолчанию |
| Проблемы, сверка | PeriodPicker month, year/month |
| Финансовая сводка | PeriodPicker month-range, yearFrom/monthFrom/yearTo/monthTo |
| Дашборд /dashboard | DashboardGrid.js, UTC day/week/month, полный период либо from/to |
| План-факт, варианты бюджета | выбор года/группировки, сохраняется специализированный выбор |
| Партнёры, выплаты, RecalcModal, BudgetFillDialog | даты сущностей и параметров записи, за пределами фильтра отчёта |
| apps/account, apps/admin | фильтры периода date/month и пресеты не обнаружены |

## Stage 1 — MEDIUM
1. Красные тесты месячных диапазонов, единственной кнопки и серверных пресетов.
2. PeriodFilter — общий вид, mode date/month/month-range, presets, onReset, onPreset.
   Переиспользовать DropdownMenu, поддержать начальный фокус и стрелки, фиксированное положение.
3. Проверка vitest, lint, build, визуального поведения. Риск — совпадающие пресеты, границы месяца, черновик.

## Stage 2 — MEDIUM
1. Стандартные потребители, включая формы ДДС, рекламу и карту покрытия.
2. Сохранить параметры, начальные даты, сброс, лимит, остальные фильтры. Убрать layout.
3. Проверки интеграций и review diff.

## Stage 3 — MEDIUM
1. Месячные виджеты и ОПиУ. Дашборд с сохранением серверных пресетов day/week/month.
2. Тесты границ UTC и полных месяцев, сохранения старых адресов.
3. Browser smoke, документация DS, handoff, полный frontend CI, внутреннее и внешнее ревью.

Разметка сохраняет токены ДС, не добавляем зависимости. Бизнес-логику запросов и отчётов не меняем.

Дополнение инвентаризации: график динамики остатка /finance, presetsOnly 30/60/90 дней; период независим от KPI.

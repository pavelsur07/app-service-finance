import { splitAmount } from '@/react/shared/format/amount';
import type { BudgetValueFormat } from '../budget-grid/budget-grid.types';
import type { FilterOption, Layout, Metric, Period, PlanFactCell, PlanFactColumn, PlanFactPageProps, Show } from './plan-fact.types';

const MONTHS = ['янв', 'фев', 'мар', 'апр', 'май', 'июн', 'июл', 'авг', 'сен', 'окт', 'ноя', 'дек'];
const monthName = (key: string): string => MONTHS[Number(key.slice(5, 7)) - 1];
const monthRange = (months: string[]): string =>
    `${monthName(months[0])}${months.length > 1 ? `–${monthName(months[months.length - 1])}` : ''}`;

export const METRICS: Metric[] = ['plan', 'fact', 'diff', 'percent'];
export const METRIC_LABELS: Record<Metric, string> = { plan: 'План', fact: 'Факт', diff: 'Откл.', percent: '%' };
const DIGITS: Record<BudgetValueFormat, number> = { MONEY: 0, QTY: 2, RATIO: 4, PERCENT: 1 };

export function tableMetrics(show: Show, layout: Layout, period: Period): Metric[] {
    if (show !== 'all') return [show];
    return layout === 'columns' && period === 'quarter' ? METRICS : METRICS.slice(0, 3);
}

export function formatMetric(cell: PlanFactCell, format: BudgetValueFormat, metric: Metric): string {
    const value = cell[metric];
    if (value === null) return '—';
    const decimals = metric === 'percent' ? 1 : DIGITS[format];
    const { whole, minor } = splitAmount(value, { decimals, signed: metric === 'diff' || metric === 'percent' });
    const suffix = metric === 'percent' ? ' %' : format === 'PERCENT' ? (metric === 'diff' ? ' п. п.' : ' %') : '';
    return `${whole}${minor}${suffix}`;
}

export function deviationDirection(cell: PlanFactCell): 'up' | 'down' | null {
    if (cell.diff === null || splitAmount(cell.diff, { decimals: 4 }).zero) return null;
    return cell.diff.startsWith('-') ? 'down' : 'up';
}

export function periodLabel(column: PlanFactColumn): string {
    if (column.kind === 'month') return monthName(column.key);
    const label = `${column.key.slice(-1)} кв.`;
    return column.state === 'partial' ? `${label} (${monthRange(column.months)})` : label;
}

export function totalLabel(months: string[]): string {
    if (months.length === 0) return 'Итого';
    return months.length === 12 ? 'Итого за год' : `Итого (${monthRange(months)})`;
}

export interface SelectionRow {
    option: FilterOption;
    checked: boolean;
    implied: boolean;
}

/** Дочерние проекты входят в выбор родителя и не отправляются отдельными id. */
export function selectionRows(options: FilterOption[], selected: ReadonlySet<string>): SelectionRow[] {
    let parentLevel: number | null = null;
    return options.map((option) => {
        const level = option.level ?? 1;
        if (parentLevel !== null && level <= parentLevel) parentLevel = null;
        const implied = parentLevel !== null;
        const checked = implied || selected.has(option.id);
        if (checked && !implied) parentLevel = level;
        return { option, checked, implied };
    });
}

export function explicitIds(rows: SelectionRow[]): string[] {
    return rows.filter((row) => row.checked && !row.implied).map((row) => row.option.id);
}

export function selectedQuery(rows: SelectionRow[]): string[] {
    return rows.every((row) => row.checked) ? [] : explicitIds(rows);
}

/** Подпись пилюли «2 из 5» на бумаге не раскрыть: там — названия выбранных. */
const names = (label: string, options: FilterOption[]): string =>
    label === 'Все' ? label : options.filter((option) => option.selected).map((option) => option.name).join(', ');

/** Что показано — для распечатки: панель фильтров там скрыта. */
export function printScope(data: Pick<PlanFactPageProps, 'version' | 'projectOptions' | 'projectLabel' | 'centerOptions' | 'centerLabel'>): string {
    return [
        ...(data.version === null ? [] : [`Вариант: ${data.version.name} · ${data.version.statusLabel}`]),
        ...(data.projectOptions.length > 1 || data.centerOptions.length > 1
            ? [`Проект: ${names(data.projectLabel, data.projectOptions)}`, `ЦФО: ${names(data.centerLabel, data.centerOptions)}`]
            : []),
    ].join(' · ');
}

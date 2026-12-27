import { count, money, percent } from '../../shared/format';
import type { FactCell } from '../../shared/types';

/** Колонки сортировки API. */
export const SORTS = ['plan_qty', 'fact_qty', 'qty_dev', 'qty_pct', 'plan_amount', 'fact_amount', 'amount_dev', 'amount_pct', 'plan_gross', 'fact_gross', 'gross_dev'] as const;
export type Sort = (typeof SORTS)[number];

export interface Column {
    id: string;
    label: string;
    /** Полное название — подсказка заголовка. */
    title: string;
    sort?: Sort;
    /** Узкая колонка: штуки и проценты. */
    narrow?: boolean;
    /** Справочная: приглушена. */
    muted?: boolean;
    /** Процент выполнения: провал подсвечивается. */
    completion?: (cell: FactCell) => string | null;
    text: (cell: FactCell) => string;
}

export interface ColumnGroup {
    label: string;
    title?: string;
    columns: readonly Column[];
}

const rub = (value: string | null): string => money(value, 0);

/** Шапка «РнП» в два уровня: группа → короткая подпись. */
export const GROUPS: readonly ColumnGroup[] = [
    {
        label: 'Продажи, шт',
        columns: [
            { id: 'plan-qty', label: 'План', title: 'Продажи по плану, шт', sort: 'plan_qty', narrow: true, text: (c) => count(c.plan.qty) },
            { id: 'fact-qty', label: 'Факт', title: 'Продано, шт', sort: 'fact_qty', narrow: true, text: (c) => count(c.fact.qty) },
            { id: 'qty-dev', label: 'Откл.', title: 'Факт − план, шт', sort: 'qty_dev', narrow: true, text: (c) => count(c.qty_deviation) },
            { id: 'qty-pct', label: '%', title: 'Выполнение плана по шт, %', sort: 'qty_pct', narrow: true, completion: (c) => c.qty_completion, text: (c) => percent(c.qty_completion) },
        ],
    },
    {
        label: 'Продажи, ₽',
        columns: [
            { id: 'plan-amount', label: 'План', title: 'Продажи по плану до СПП, ₽', sort: 'plan_amount', text: (c) => rub(c.plan.amount) },
            { id: 'fact-amount', label: 'Факт', title: 'Продажи до СПП, ₽', sort: 'fact_amount', text: (c) => rub(c.fact.amount) },
            { id: 'amount-dev', label: 'Откл.', title: 'Факт − план, ₽', sort: 'amount_dev', text: (c) => rub(c.amount_deviation) },
            { id: 'amount-pct', label: '%', title: 'Выполнение плана по ₽, %', sort: 'amount_pct', narrow: true, completion: (c) => c.amount_completion, text: (c) => percent(c.amount_completion) },
        ],
    },
    {
        label: 'Ср. чек, ₽',
        columns: [
            { id: 'plan-check', label: 'План', title: 'Средний чек по плану до СПП, ₽', text: (c) => rub(c.plan.average_check) },
            { id: 'fact-check', label: 'Факт', title: 'Средний чек до СПП, ₽', text: (c) => rub(c.fact.average_check) },
        ],
    },
    {
        label: 'ВП, ₽',
        title: 'Валовая прибыль: продажи минус себестоимость',
        columns: [
            { id: 'plan-gross', label: 'План', title: 'Валовая прибыль по плану, ₽', sort: 'plan_gross', text: (c) => rub(c.plan.gross_profit) },
            { id: 'fact-gross', label: 'Факт', title: 'Валовая прибыль, ₽', sort: 'fact_gross', text: (c) => rub(c.fact.gross_profit) },
            { id: 'gross-dev', label: 'Откл.', title: 'Валовая прибыль: факт − план, ₽', sort: 'gross_dev', text: (c) => rub(c.gross_profit_deviation) },
        ],
    },
    {
        label: 'Ozon, шт',
        title: 'Справочно, только Ozon',
        columns: [
            { id: 'ordered', label: 'Заказ.', title: 'Ozon: заказано, шт', narrow: true, muted: true, text: (c) => count(c.ordered_qty) },
            { id: 'in-transit', label: 'В пути', title: 'Ozon: в пути — заказано − продано − отменено, шт', narrow: true, muted: true, text: (c) => count(c.in_transit_qty) },
            { id: 'cancelled', label: 'Отмен.', title: 'Ozon: отменено и возвращено до выкупа, шт', narrow: true, muted: true, text: (c) => count(c.cancelled_qty) },
        ],
    },
];

export const COLUMNS: readonly Column[] = GROUPS.flatMap((group) => group.columns);

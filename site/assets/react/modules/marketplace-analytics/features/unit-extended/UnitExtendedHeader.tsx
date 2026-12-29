import React from 'react';
import type { BuyoutColumns } from './unitExtended.types';
import { BUYOUT_GROUPS } from './buyoutColumns';
import { cn } from '@/react/shared/lib/cn';
import { SortHeader } from '@/react/shared/ui/SortHeader';
import styles from './UnitExtendedTable.module.css';

export type SortField =
    | keyof BuyoutColumns
    | 'sku'
    | 'title'
    | 'sellerArticle'
    | 'tags'
    | 'abcRevenue'
    | 'abcProfit'
    | 'revenue'
    | 'quantity'
    | 'averageCheckRub'
    | 'returnsTotal'
    | 'returnsQuantity'
    | 'revenueWithSpp'
    | 'vat'
    | 'costPriceTotal'
    | 'costPriceSold'
    | 'costPriceReturns'
    | 'costPriceUnit'
    | 'stockQty'
    | 'stockCapitalRub'
    | 'commission'
    | 'commissionAverageRub'
    | 'adSpend'
    | 'cacRub'
    | 'drrPercent'
    | 'logistics'
    | 'otherCosts'
    | 'totalCosts'
    | 'profitUnit'
    | 'profit'
    | 'marginPercent'
    | 'roiPercent';

export type SortDir = 'asc' | 'desc';

export const HEADERS: { field: SortField; label: React.ReactNode; align?: string; tooltip?: string; className?: string }[] = [
    { field: 'sku', label: 'SKU' },
    { field: 'title', label: 'Наименование' },
    { field: 'sellerArticle', label: 'Артикул' },
    { field: 'tags', label: 'Теги', className: styles.tags },
    { field: 'abcRevenue', label: 'ABC выр.', align: 'text-center', tooltip: 'ABC по нетто-выручке (выручка − возвраты): A — первые 80% выручки, B — следующие 15%, C — остальные 5% и товары без выручки' },
    { field: 'abcProfit', label: 'ABC приб.', align: 'text-center', tooltip: 'ABC по прибыли: A — первые 80% прибыли, B — следующие 15%, C — остальные 5%, D — убыток (прибыль ≤ 0)' },
    { field: 'revenue', label: 'Выручка', align: 'text-end' },
    { field: 'quantity', label: 'Кол-во', align: 'text-end' },
    { field: 'averageCheckRub', label: 'Сред. чек', align: 'text-end', tooltip: 'Средний чек: (выручка − возвраты) / (продано − возвращено, шт.)' },
    { field: 'returnsTotal', label: 'Возвраты', align: 'text-end' },
    { field: 'returnsQuantity', label: 'Кол-во', align: 'text-end', tooltip: 'Возвращено, шт.' },
    { field: 'revenueWithSpp', label: 'Выручка с СПП', align: 'text-end', tooltip: 'Продажи − возвраты по цене с СПП (цена покупателя)' },
    { field: 'vat', label: 'НДС', align: 'text-end', tooltip: 'Начисленный НДС без вычетов: выручка с СПП до исключения самовыкупов × ставка / (100 + ставка). Ставка — из налогового профиля компании на месяц операции' },
    { field: 'costPriceTotal', label: 'Себестоимость', align: 'text-end', tooltip: 'Себестоимость продаж за вычетом возвращённой' },
    { field: 'costPriceSold', label: <>Себестоимость<br />продаж</>, align: 'text-end', tooltip: 'Все продажи до возврата себестоимости' },
    { field: 'costPriceReturns', label: <>Возврат себест.:<br />возвраты</>, align: 'text-end', tooltip: 'Себестоимость товаров, возвращённых покупателями' },
    { field: 'costPriceUnit', label: 'Себест. ед.', align: 'text-end' },
    { field: 'stockQty', label: 'Ост. шт.', align: 'text-end' },
    { field: 'stockCapitalRub', label: <>Остаток на МП<br />FBO/FBS/RFBS</>, align: 'text-end' },
    { field: 'commission', label: 'Комиссия', align: 'text-end' },
    { field: 'commissionAverageRub', label: 'Ком. сред.', align: 'text-end' },
    { field: 'adSpend', label: 'Реклама', align: 'text-end', tooltip: 'Рекламные расходы' },
    { field: 'cacRub', label: 'CAC,р', align: 'text-end' },
    { field: 'drrPercent', label: 'ДРР(п) %', align: 'text-end', tooltip: 'Доля рекламных расходов от продаж' },
    { field: 'logistics', label: 'Логистика', align: 'text-end' },
    { field: 'otherCosts', label: 'Прочие затраты', align: 'text-end' },
    { field: 'totalCosts', label: 'Итого затрат', align: 'text-end' },
    { field: 'profitUnit', label: 'Прибыль ед.', align: 'text-end', tooltip: 'Прибыль после НДС на 1 нетто-проданную единицу (продажи − возвраты)' },
    { field: 'profit', label: 'Прибыль', align: 'text-end', tooltip: 'Выручка − возвраты − НДС − себестоимость − итого затрат' },
    { field: 'marginPercent', label: 'Маржа %', align: 'text-end' },
    { field: 'roiPercent', label: 'ROI %', align: 'text-end' },
];

interface UnitExtendedHeaderProps {
    showBuyouts: boolean;
    sortField: SortField;
    sortDir: SortDir;
    onSort: (field: SortField) => void;
    /** Копия шапки: ширины колонок в порядке ячеек DOM, без ячеек групп (useFixedHeader). */
    widths?: number[];
}

const sum = (values: number[]): number => values.reduce((total, value) => total + value, 0);

/** Строки шапки для таблицы и её закреплённой копии. Закреплённые колонки копии держит `.clone`. */
export function UnitExtendedHeader({ showBuyouts, sortField, sortDir, onSort, widths }: UnitExtendedHeaderProps): JSX.Element {
    const rowSpan = showBuyouts ? 2 : undefined;
    const groupsStart = HEADERS.length + 1;

    const widthStyle = (i: number): React.CSSProperties => {
        const w = widths?.[i];
        return w !== undefined ? { width: w, minWidth: w, maxWidth: w } : {};
    };
    const frozenClass = (field: SortField): string => {
        if (field === 'sku') return `${styles.frozen} ${styles.frozenSku}`;
        if (field === 'title') return `${styles.frozen} ${styles.frozenTitle}`;
        return '';
    };
    const sortProps = (field: SortField): { active: boolean; dir: SortDir; focusable: boolean; onSort: () => void } => ({
        active: sortField === field,
        dir: sortDir,
        focusable: widths === undefined,
        onSort: () => onSort(field),
    });

    let offset = 0;
    const groups = BUYOUT_GROUPS.map((group) => {
        const start = offset;
        offset += group.columns.length;
        return { ...group, start };
    });
    // В копии нет своей прокрутки: название группы сдвигает CSS по её положению и ширине.
    const groupStyle = (start: number, count: number): React.CSSProperties => (widths === undefined ? {} : {
        ['--unit-group-left' as string]: `${sum(widths.slice(0, HEADERS.length)) + sum(widths.slice(groupsStart, groupsStart + start))}px`,
        ['--unit-group-width' as string]: `${sum(widths.slice(groupsStart + start, groupsStart + start + count))}px`,
    });

    return (
        <>
            <tr>
                {HEADERS.map((h, i) => (
                    <SortHeader
                        key={h.field}
                        {...sortProps(h.field)}
                        rowSpan={rowSpan}
                        className={cn(h.align, h.className, frozenClass(h.field))}
                        style={widthStyle(i)}
                        title={h.tooltip}
                    >
                        {h.label}
                    </SortHeader>
                ))}
                {showBuyouts && groups.map(({ label, columns, start }) => (
                    <th key={label} scope="colgroup" colSpan={columns.length} className={cn(styles.group, styles.groupStart)} style={groupStyle(start, columns.length)}>
                        <span className={styles.groupLabel}>{label}</span>
                    </th>
                ))}
                <th className={cn('text-end', showBuyouts && styles.groupStart)} rowSpan={rowSpan} style={widthStyle(HEADERS.length)}>
                    Все затраты
                </th>
            </tr>
            {showBuyouts && (
                <tr>
                    {groups.flatMap(({ columns, start }) => columns.map(({ field, label, tooltip }, i) => (
                        <SortHeader
                            key={field}
                            {...sortProps(field)}
                            className={cn('text-end', i === 0 && styles.groupStart)}
                            style={widthStyle(groupsStart + start + i)}
                            title={tooltip}
                        >
                            {label}
                        </SortHeader>
                    )))}
                </tr>
            )}
        </>
    );
}

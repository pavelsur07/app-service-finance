import type { operations } from '@/api/schema';
import type { SortDir } from '@/react/shared/ui/sort';
import type { SkuMetrics } from './sku-economics.types';

/** Значения `sort` API: id колонок отчёта, `sku` и `title`. */
export type SortId = NonNullable<NonNullable<operations['get_api_marketplace_economics_sku']['parameters']['query']>['sort']>;

/** listing — текст листинга, abc — класс, quantity — штуки, money — ₽, percent — %. */
export type ColumnKind = 'listing' | 'abc' | 'quantity' | 'money' | 'percent';

export interface Column {
    /** Значение `sort` и `data-column`; под этим id колонка хранится в скрытых. */
    id: Exclude<SortId, 'sku' | 'title'>;
    kind: ColumnKind;
    /** Верхняя строка шапки. */
    group: string;
    /** Подпись под группой. */
    short: string;
    /** Полное название: подсказка заголовка и окно «Колонки». */
    label: string;
    hint?: string;
    /** Поле показателя в ответе API (money, percent). */
    metric?: Exclude<keyof SkuMetrics, 'sales_qty' | 'returns_qty'>;
    /** Не скрывается окном «Колонки». */
    required?: boolean;
    /** Только при разнесении затрат без товара. */
    allocatedOnly?: boolean;
}

/** Колонки отчёта по порядку; колонки одной группы идут подряд. */
const COLUMNS: readonly Column[] = [
    // Категория и теги — из модуля Marketplace, в строках итогов и групп пусты.
    { id: 'category', kind: 'listing', group: 'Листинг', short: 'Категория', label: 'Категория листинга' },
    { id: 'tags', kind: 'listing', group: 'Листинг', short: 'Теги', label: 'Теги листинга' },
    { id: 'abcRevenue', kind: 'abc', group: 'ABC', short: 'Оборот', label: 'ABC по обороту за вычетом возвратов', hint: 'ABC по обороту: A — первые 80 %, B — следующие 15 %, C — остальные и SKU с оборотом ≤ 0' },
    { id: 'abcProfit', kind: 'abc', group: 'ABC', short: 'СМ3', label: 'ABC по прибыли СМ3', hint: 'ABC по СМ3: A — первые 80 %, B — следующие 15 %, C — остальные прибыльные SKU, D — СМ3 ≤ 0', allocatedOnly: true },
    { id: 'sales', kind: 'quantity', group: 'Продажи', short: 'Прод., шт', label: 'Продано, шт.', required: true },
    { id: 'revenue', kind: 'money', metric: 'revenue', group: 'Выручка', short: 'до СПП', label: 'Выручка, ₽', required: true },
    { id: 'revenueWithSpp', kind: 'money', metric: 'revenue_with_spp', group: 'Выручка', short: 'с СПП', label: 'Выручка с СПП, ₽' },
    { id: 'spp', kind: 'money', metric: 'spp', group: 'Выручка', short: 'СПП', label: 'СПП, ₽' },
    { id: 'vat', kind: 'money', metric: 'vat', group: 'Выручка', short: 'НДС', label: 'НДС к уплате, ₽' },
    { id: 'revenueNet', kind: 'money', metric: 'revenue_net', group: 'Выручка', short: 'без НДС', label: 'Выручка без НДС, ₽' },
    { id: 'costPrice', kind: 'money', metric: 'cost_price', group: 'Товар', short: 'Себест.', label: 'Себестоимость, ₽' },
    { id: 'gross', kind: 'money', metric: 'gross', group: 'Товар', short: 'Выр. − себест.', label: 'Выручка без НДС − себестоимость, ₽' },
    { id: 'commission', kind: 'money', metric: 'commission', group: 'Расходы МП', short: 'Комиссия', label: 'Комиссия, ₽' },
    { id: 'logisticsTo', kind: 'money', metric: 'logistics_to', group: 'Расходы МП', short: 'Лог. туда', label: 'Логистика туда, ₽' },
    { id: 'logisticsBack', kind: 'money', metric: 'logistics_back', group: 'Расходы МП', short: 'Лог. обр.', label: 'Логистика обратно, ₽' },
    { id: 'acquiring', kind: 'money', metric: 'acquiring', group: 'Расходы МП', short: 'Эквайр.', label: 'Эквайринг, ₽' },
    { id: 'otherMd1', kind: 'money', metric: 'other_md1', group: 'Расходы МП', short: 'Прочие', label: 'Прочие СМ1, ₽' },
    { id: 'md1', kind: 'money', metric: 'md1', group: 'СМ1', short: '₽', label: 'СМ1, ₽', required: true },
    { id: 'md1Pct', kind: 'percent', metric: 'md1_pct', group: 'СМ1', short: '%', label: 'СМ1, %' },
    { id: 'ads', kind: 'money', metric: 'ads', group: 'Реклама', short: '₽', label: 'Реклама, ₽' },
    { id: 'drr', kind: 'percent', metric: 'drr', group: 'Реклама', short: 'ДРР %', label: 'ДРР, %' },
    { id: 'md2', kind: 'money', metric: 'md2', group: 'СМ2', short: '₽', label: 'СМ2, ₽', required: true },
    { id: 'md2Pct', kind: 'percent', metric: 'md2_pct', group: 'СМ2', short: '%', label: 'СМ2, %' },
    { id: 'overhead', kind: 'money', metric: 'overhead', group: 'Склад и пр. МП', short: '₽', label: 'Склад и прочие МП, ₽', allocatedOnly: true },
    { id: 'full', kind: 'money', metric: 'full', group: 'СМ3', short: '₽', label: 'СМ3, ₽', required: true, allocatedOnly: true },
    { id: 'fullPct', kind: 'percent', metric: 'full_pct', group: 'СМ3', short: '%', label: 'СМ3, %', required: true, allocatedOnly: true },
    { id: 'costPricePerUnit', kind: 'money', metric: 'cost_price_per_unit', group: 'На единицу', short: 'Себест./ед.', label: 'Средняя себестоимость единицы, ₽' },
    { id: 'logisticsPerUnit', kind: 'money', metric: 'logistics_per_unit', group: 'На единицу', short: 'Логист./ед.', label: 'Доставка туда и обратно на единицу, ₽' },
    { id: 'cacPerUnit', kind: 'money', metric: 'cac_per_unit', group: 'На единицу', short: 'CAC/ед.', label: 'Расходы на рекламу на единицу, ₽' },
    { id: 'averageCheck', kind: 'money', metric: 'average_check', group: 'На единицу', short: 'Ср. чек', label: 'Средний чек на единицу, ₽', hint: 'Выручка до СПП с учётом возвратов на проданную единицу за вычетом возвратов' },
];

/**
 * Колонки вида. Без разнесения затрат нет СМ3 и ABC по прибыли, а «СМ2, %» — процент
 * итогового уровня и не скрывается.
 */
export function columnsFor(allocated: boolean): Column[] {
    return COLUMNS
        .filter((column) => allocated || !column.allocatedOnly)
        .map((column) => (column.id === 'md2Pct' ? { ...column, required: !allocated } : column));
}

/** Скрытые хранятся по id и относятся только к необязательным колонкам: новая колонка видна сразу. */
export function visibleColumns(columns: readonly Column[], hidden: readonly string[]): Column[] {
    return columns.filter((column) => column.required || !hidden.includes(column.id));
}

/** Переключить колонку; id колонок другого вида (с разнесением / без) в списке сохраняются. */
export function toggleHidden(hidden: readonly string[], id: string): string[] {
    return hidden.includes(id) ? hidden.filter((item) => item !== id) : [...hidden, id];
}

export interface HeaderGroup {
    name: string;
    /** Сколько колонок группы показано. */
    span: number;
}

/** Верхняя строка шапки по показанным колонкам: группа без колонок в неё не попадает. */
export function headerGroups(columns: readonly Column[]): HeaderGroup[] {
    const groups: HeaderGroup[] = [];
    for (const column of columns) {
        const last = groups[groups.length - 1];
        if (last !== undefined && last.name === column.group) {
            last.span += 1;
        } else {
            groups.push({ name: column.group, span: 1 });
        }
    }

    return groups;
}

export const DEFAULT_SORT: SortId = 'md2';

const SORT_IDS: readonly string[] = ['sku', 'title', ...COLUMNS.map((column) => column.id)];

export function isSortId(value: string | null): value is SortId {
    return value !== null && SORT_IDS.includes(value);
}

const TEXT_SORTS: readonly SortId[] = ['sku', 'title', 'category', 'tags'];

/** Первый клик по заголовку: текст — по алфавиту, числа и ABC — с большего (класс A первым). */
export function firstDir(sort: SortId): SortDir {
    return TEXT_SORTS.includes(sort) ? 'asc' : 'desc';
}

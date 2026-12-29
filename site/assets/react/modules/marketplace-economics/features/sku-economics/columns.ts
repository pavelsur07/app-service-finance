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
    decimals?: 1 | 2;
    /** Поле показателя в ответе API (money, percent). */
    metric?: Exclude<keyof SkuMetrics, 'sales_qty' | 'returns_qty' | 'stock_qty' | 'self_buyout_qty' | 'cost_details'>;
    /** Не скрывается окном «Колонки». */
    required?: boolean;
    /** Только при разнесении затрат без товара. */
    allocatedOnly?: boolean;
    /** Только в управленческом виде: «как в отчёте МП» самовыкупы — обычные продажи. */
    selfBuyoutOnly?: boolean;
}

/** Колонки отчёта по порядку; колонки одной группы идут подряд. */
const COLUMNS: readonly Column[] = [
    // Категория и теги — из модуля Marketplace, в строках итогов и групп пусты.
    { id: 'supplierSku', kind: 'listing', group: 'Листинг', short: 'Артикул', label: 'Артикул продавца' },
    { id: 'category', kind: 'listing', group: 'Листинг', short: 'Категория', label: 'Категория листинга' },
    { id: 'tags', kind: 'listing', group: 'Листинг', short: 'Теги', label: 'Теги листинга' },
    { id: 'abcRevenue', kind: 'abc', group: 'ABC', short: 'Оборот', label: 'ABC по обороту за вычетом возвратов', hint: 'ABC по обороту: A — первые 80 %, B — следующие 15 %, C — остальные и SKU с оборотом ≤ 0' },
    { id: 'abcProfit', kind: 'abc', group: 'ABC', short: 'СМ3', label: 'ABC по прибыли СМ3', hint: 'ABC по СМ3: A — первые 80 %, B — следующие 15 %, C — остальные прибыльные SKU, D — СМ3 ≤ 0', allocatedOnly: true },
    { id: 'sales', kind: 'quantity', group: 'Продажи', short: 'Прод., шт', label: 'Продано, шт.', required: true },
    { id: 'returnsQty', kind: 'quantity', group: 'Возвраты', short: 'шт.', label: 'Возвращено, шт.' },
    { id: 'returnsAmount', kind: 'money', metric: 'returns_amount', group: 'Возвраты', short: '₽', label: 'Возвраты, ₽', hint: 'Уже учтены в выручке до СПП' },
    { id: 'revenue', kind: 'money', metric: 'revenue', group: 'Выручка', short: 'до СПП', label: 'Выручка, ₽', required: true },
    { id: 'revenueWithSpp', kind: 'money', metric: 'revenue_with_spp', group: 'Выручка', short: 'с СПП', label: 'Выручка с СПП, ₽' },
    { id: 'spp', kind: 'money', metric: 'spp', group: 'Выручка', short: 'СПП', label: 'СПП, ₽' },
    { id: 'vat', kind: 'money', metric: 'vat', group: 'Выручка', short: 'НДС', label: 'НДС к уплате, ₽' },
    { id: 'revenueNet', kind: 'money', metric: 'revenue_net', group: 'Выручка', short: 'без НДС', label: 'Выручка без НДС, ₽' },
    { id: 'costPrice', kind: 'money', metric: 'cost_price', group: 'Товар', short: 'Себест.', label: 'Себестоимость, ₽', hint: 'Себестоимость продаж за вычетом возвращённой' },
    { id: 'costPriceSold', kind: 'money', metric: 'cost_price_sold', group: 'Товар', short: 'Себест. продаж', label: 'Себестоимость продаж, ₽', hint: 'Все продажи до возврата себестоимости' },
    { id: 'costPriceSoldPct', kind: 'percent', metric: 'cost_price_sold_pct', decimals: 2, group: 'Товар', short: 'Себес. %', label: 'Себес. %', hint: 'Итоговая себестоимость в процентах от выручки до СПП. Вычитаются возвраты покупателей, а в управленческом режиме также восстановленная себестоимость самовыкупов.' },
    { id: 'costPriceReturns', kind: 'money', metric: 'cost_price_returns', group: 'Товар', short: 'Возврат: возвраты', label: 'Возврат себестоимости: возвраты, ₽', hint: 'Себестоимость товаров, возвращённых покупателями' },
    { id: 'costPriceReturnsPct', kind: 'percent', metric: 'cost_price_returns_pct', decimals: 2, group: 'Товар', short: 'Возврат: возвраты %', label: 'Возврат себестоимости: возвраты, %', hint: 'Возврат себестоимости по возвратам покупателей к выручке до СПП' },
    { id: 'costPriceSelfBuyout', kind: 'money', metric: 'cost_price_self_buyout', group: 'Товар', short: 'Возврат: самовыкупы', label: 'Возврат себестоимости: самовыкупы, ₽', hint: 'Совпадает с итогом вкладки «Самовыкупы» за тот же период', selfBuyoutOnly: true },
    { id: 'gross', kind: 'money', metric: 'gross', group: 'Товар', short: 'Выр. − себест.', label: 'Выручка без НДС − себестоимость, ₽' },
    { id: 'commission', kind: 'money', metric: 'commission', group: 'Расходы МП', short: 'Комиссия', label: 'Комиссия, ₽' },
    { id: 'commissionPct', kind: 'percent', metric: 'commission_pct', decimals: 2, group: 'Расходы МП', short: 'Комиссия %', label: 'Комиссия, %', hint: 'Комиссия к выручке до СПП' },
    { id: 'logisticsTo', kind: 'money', metric: 'logistics_to', group: 'Расходы МП', short: 'Лог. туда', label: 'Логистика туда, ₽' },
    { id: 'logisticsToPct', kind: 'percent', metric: 'logistics_to_pct', decimals: 2, group: 'Расходы МП', short: 'Лог. туда %', label: 'Логистика туда, %', hint: 'Логистика туда к выручке до СПП' },
    { id: 'logisticsBack', kind: 'money', metric: 'logistics_back', group: 'Расходы МП', short: 'Лог. обр.', label: 'Логистика обратно, ₽' },
    { id: 'logisticsBackPct', kind: 'percent', metric: 'logistics_back_pct', decimals: 2, group: 'Расходы МП', short: 'Лог. обр. %', label: 'Логистика обратно, %', hint: 'Логистика обратно к выручке до СПП' },
    { id: 'acquiring', kind: 'money', metric: 'acquiring', group: 'Расходы МП', short: 'Эквайр.', label: 'Эквайринг, ₽' },
    { id: 'acquiringPct', kind: 'percent', metric: 'acquiring_pct', decimals: 2, group: 'Расходы МП', short: 'Эквайр. %', label: 'Эквайринг, %', hint: 'Эквайринг к выручке до СПП' },
    { id: 'otherMd1', kind: 'money', metric: 'other_md1', group: 'Расходы МП', short: 'Прочие', label: 'Прочие СМ1, ₽' },
    { id: 'otherMd1Pct', kind: 'percent', metric: 'other_md1_pct', decimals: 2, group: 'Расходы МП', short: 'Прочие %', label: 'Прочие СМ1, %', hint: 'Прочие СМ1 к выручке до СПП' },
    { id: 'md1', kind: 'money', metric: 'md1', group: 'СМ1', short: '₽', label: 'СМ1, ₽', required: true },
    { id: 'md1Pct', kind: 'percent', metric: 'md1_pct', group: 'СМ1', short: '%', label: 'СМ1, %' },
    { id: 'advertising', kind: 'money', metric: 'advertising', group: 'Продвижение', short: 'Реклама', label: 'Реклама за клики и заказы, ₽' },
    { id: 'advertisingPct', kind: 'percent', metric: 'advertising_pct', decimals: 2, group: 'Продвижение', short: 'Реклама %', label: 'Реклама за клики и заказы, %', hint: 'Реклама за клики и заказы к выручке до СПП' },
    { id: 'subscriptions', kind: 'money', metric: 'subscriptions', group: 'Продвижение', short: 'Подписки', label: 'Подписки и Premium, ₽' },
    { id: 'subscriptionsPct', kind: 'percent', metric: 'subscriptions_pct', decimals: 2, group: 'Продвижение', short: 'Подписки %', label: 'Подписки и Premium, %', hint: 'Подписки и Premium к выручке до СПП' },
    { id: 'otherPromotion', kind: 'money', metric: 'other_promotion', group: 'Продвижение', short: 'Прочее', label: 'Прочее продвижение, ₽' },
    { id: 'otherPromotionPct', kind: 'percent', metric: 'other_promotion_pct', decimals: 2, group: 'Продвижение', short: 'Прочее %', label: 'Прочее продвижение, %', hint: 'Прочее продвижение к выручке до СПП' },
    { id: 'ads', kind: 'money', metric: 'ads', group: 'Продвижение', short: 'Всего', label: 'Всего продвижение, ₽' },
    { id: 'drr', kind: 'percent', metric: 'drr', group: 'Продвижение', short: 'ДРР %', label: 'ДРР, %', hint: 'Все расходы на продвижение к выручке до СПП' },
    { id: 'md2', kind: 'money', metric: 'md2', group: 'СМ2', short: '₽', label: 'СМ2, ₽', required: true },
    { id: 'md2Pct', kind: 'percent', metric: 'md2_pct', group: 'СМ2', short: '%', label: 'СМ2, %' },
    { id: 'overhead', kind: 'money', metric: 'overhead', group: 'Склад и пр. МП', short: '₽', label: 'Склад и прочие МП, ₽', allocatedOnly: true },
    { id: 'totalCosts', kind: 'money', metric: 'total_costs', group: 'Затраты МП', short: 'Итого', label: 'Итого затрат МП, ₽', hint: 'Все расходы МП с компенсациями, без себестоимости и НДС. Нажмите на сумму для расшифровки' },
    { id: 'full', kind: 'money', metric: 'full', group: 'СМ3', short: '₽', label: 'СМ3, ₽', required: true, allocatedOnly: true },
    { id: 'fullPct', kind: 'percent', metric: 'full_pct', group: 'СМ3', short: '%', label: 'СМ3, %', required: true, allocatedOnly: true },
    { id: 'roi', kind: 'percent', metric: 'roi', group: 'СМ3', short: 'ROI %', label: 'ROI, %', hint: 'СМ3 к себестоимости за вычетом возвратов', allocatedOnly: true },
    { id: 'md1PerUnit', kind: 'money', metric: 'md1_per_unit', group: 'На единицу', short: 'СМ1/ед.', label: 'СМ1 на единицу, ₽' },
    { id: 'md2PerUnit', kind: 'money', metric: 'md2_per_unit', group: 'На единицу', short: 'СМ2/ед.', label: 'СМ2 на единицу, ₽' },
    { id: 'fullPerUnit', kind: 'money', metric: 'full_per_unit', group: 'На единицу', short: 'СМ3/ед.', label: 'СМ3 на единицу, ₽', allocatedOnly: true },
    { id: 'commissionPerUnit', kind: 'money', metric: 'commission_per_unit', group: 'На единицу', short: 'Ком./ед.', label: 'Средняя комиссия на единицу, ₽' },
    { id: 'costPricePerUnit', kind: 'money', metric: 'cost_price_per_unit', group: 'На единицу', short: 'Себест./ед.', label: 'Средняя себестоимость единицы, ₽' },
    { id: 'logisticsPerUnit', kind: 'money', metric: 'logistics_per_unit', group: 'На единицу', short: 'Логист./ед.', label: 'Доставка туда и обратно на единицу, ₽' },
    { id: 'cacPerUnit', kind: 'money', metric: 'cac_per_unit', group: 'На единицу', short: 'CAC/ед.', label: 'Продвижение на единицу (CAC), ₽' },
    { id: 'averageCheck', kind: 'money', metric: 'average_check', group: 'На единицу', short: 'Ср. чек', label: 'Средний чек на единицу, ₽', hint: 'Выручка до СПП с учётом возвратов на проданную единицу за вычетом возвратов' },
    { id: 'selfBuyoutQty', kind: 'quantity', group: 'Самовыкупы', short: 'шт.', label: 'Самовыкупы, шт.', hint: 'Отмеченные штуки, учтённые в продажах дня. Не входят в «Продано»', selfBuyoutOnly: true },
    { id: 'selfBuyout', kind: 'money', metric: 'self_buyout', group: 'Самовыкупы', short: '₽', label: 'Стоимость самовыкупов, ₽', hint: 'Вознаграждение агента + стоимость невозвращённого товара. В СМ2 входят обе цели, в продвижение — только рекламные выкупы.', selfBuyoutOnly: true },
    { id: 'selfBuyoutPerUnit', kind: 'money', metric: 'self_buyout_per_unit', group: 'Самовыкупы', short: '₽/шт.', label: 'Стоимость одного самовыкупа, ₽', selfBuyoutOnly: true },
    { id: 'selfBuyoutShare', kind: 'percent', metric: 'self_buyout_share', group: 'Самовыкупы', short: 'Доля %', label: 'Доля самовыкупов, %', hint: 'Самовыкупы от всех проданных штук, включая самовыкупы', selfBuyoutOnly: true },
    { id: 'goodsReturn', kind: 'money', metric: 'goods_return', group: 'Самовыкупы', short: 'Возврат товара', label: 'Возврат товара выкупом, ₽', hint: 'Часть стоимости самовыкупов с целью «Возврат товара»: входит в СМ2, но не в продвижение, ДРР и CAC', selfBuyoutOnly: true },
    { id: 'stockQty', kind: 'quantity', group: 'Остатки', short: 'шт.', label: 'Остаток на конец периода, шт.' },
    { id: 'stockValue', kind: 'money', metric: 'stock_value', group: 'Остатки', short: '₽', label: 'Стоимость остатка, ₽', hint: 'Остаток × себестоимость на конец периода. Итоги по известным ценам' },
];

/**
 * Колонки вида. Без разнесения затрат нет СМ3 и ABC по прибыли, а «СМ2, %» — процент
 * итогового уровня и не скрывается. «Как в отчёте МП» (`selfBuyouts = false`) — без колонок самовыкупов.
 */
export function columnsFor(allocated: boolean, selfBuyouts = true): Column[] {
    return COLUMNS
        .filter((column) => (allocated || !column.allocatedOnly) && (selfBuyouts || !column.selfBuyoutOnly))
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

const TEXT_SORTS: readonly SortId[] = ['sku', 'title', 'supplierSku', 'category', 'tags'];

/** Первый клик по заголовку: текст — по алфавиту, числа и ABC — с большего (класс A первым). */
export function firstDir(sort: SortId): SortDir {
    return TEXT_SORTS.includes(sort) ? 'asc' : 'desc';
}

import type { FunnelConversions, FunnelSort, FunnelStages } from './funnel.types';

export interface Stage {
    sort: FunnelSort;
    label: string;
    value: keyof FunnelStages;
    /** Под числом — конверсия из предыдущей ступени. */
    conversion?: keyof FunnelConversions;
}

/** Колонки таблицы в порядке воронки. */
export const STAGES: readonly Stage[] = [
    { sort: 'impressions', label: 'Показы', value: 'impressions' },
    { sort: 'card_views', label: 'Переходы в карточку', value: 'card_views', conversion: 'card_views' },
    { sort: 'cart_adds', label: 'В корзину', value: 'cart_adds', conversion: 'cart_adds' },
    { sort: 'orders', label: 'Заказы', value: 'orders', conversion: 'orders' },
    { sort: 'revenue_minor', label: 'Выручка заказов, ₽', value: 'revenue' },
    { sort: 'buyouts', label: 'Выкупы', value: 'buyouts', conversion: 'buyouts' },
    { sort: 'cancels', label: 'Отмены', value: 'cancels', conversion: 'cancels' },
    { sort: 'returns', label: 'Возвраты', value: 'returns' },
];

export const DEFAULT_SORT: FunnelSort = 'orders';

import type { SkuMetrics } from './sku-economics.types';

type MoneyKey = { [K in keyof SkuMetrics]: SkuMetrics[K] extends string ? K : never }[keyof SkuMetrics];

interface Kpi {
    key: MoneyKey;
    label: string;
}

const costs: Kpi = { key: 'total_costs', label: 'Затраты МП' };

export function kpiGroups(allocated: boolean): { main: Kpi[]; extra: Kpi[] } {
    const main: Kpi[] = [
        { key: 'revenue', label: 'Выручка до СПП' },
        { key: 'md1', label: 'СМ1' },
        { key: 'md2', label: 'СМ2' },
    ];
    const extra: Kpi[] = [
        { key: 'returns_amount', label: 'Возвраты' },
        { key: 'vat', label: 'НДС к уплате' },
        { key: 'cost_price', label: 'Себестоимость' },
        { key: 'commission', label: 'Комиссия' },
        { key: 'logistics_to', label: 'Логистика туда' },
        { key: 'logistics_back', label: 'Логистика обратно' },
        { key: 'ads', label: 'Продвижение' },
    ];
    if (allocated) {
        main.push({ key: 'full', label: 'СМ3' });
        extra.push(costs);
    } else {
        main.splice(1, 0, costs);
    }

    return { main, extra };
}

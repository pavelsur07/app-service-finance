import type { BuyoutColumns, CostGroupBreakdown } from '../unitExtended.types';

export interface OrderAdAccrual {
    campaignId: string | null;
    date: string;
    amount: number;
}

export interface OrderAdsSummary {
    linked: number;
    estimated: number;
    unlinked: number;
    lastAccrualDate: string | null;
    accruals: OrderAdAccrual[];
}

export interface WidgetsSummary extends BuyoutColumns {
    revenue: number;
    returnsTotal: number;
    /** НДС с выручки по цене с СПП (P&L-знак); 0 — компания без НДС. */
    vat: number;
    /** В периоде есть месяц со ставкой НДС больше 0. */
    vatPayer: boolean;
    /** Операции без цены с СПП в месяцах с НДС: в vat не вошли. */
    vatMissingRows: number;
    costPriceTotal: number;
    totalCosts: number;
    profit: number;
    marginPercent: number | null;
    /** Реклама по начислениям маркетплейса (P&L-знак) — справка; null под фильтром тегов. */
    adAccrued: number | null;
    orderAds?: OrderAdsSummary | null;
    widgetGroups: CostGroupBreakdown[];
}

export interface WidgetsApiResponse {
    current: WidgetsSummary;
    previous: WidgetsSummary;
    period: {
        from: string;
        to: string;
        previousFrom: string;
        previousTo: string;
    };
}

export type WidgetType = 'income' | 'expense' | 'profit';

export interface WidgetCardConfig {
    key: string;
    label: string;
    type: WidgetType;
    icon: string;
    getValue: (s: WidgetsSummary) => number;
    /** Строка-справка под суммой карточки; null — не показывать. */
    getNote?: (s: WidgetsSummary) => string | null;
}

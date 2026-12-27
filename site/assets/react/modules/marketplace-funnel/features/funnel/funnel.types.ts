import type { components, operations } from '@/api/schema';

export type FunnelReport = components['schemas']['FunnelResponse'];
export type FunnelRow = components['schemas']['FunnelRowResponse'];
export type FunnelStages = components['schemas']['FunnelStagesResponse'];
export type FunnelConversions = FunnelRow['conversions'];
/** Колонки сортировки API — ступени экрана. */
export type FunnelSort = NonNullable<NonNullable<operations['get_api_marketplace_funnel']['parameters']['query']>['sort']>;

/** Код → подпись. */
export interface FunnelLabels {
    channelLabels: Readonly<Record<string, string>>;
    sourceLabels: Readonly<Record<string, string>>;
}

/** Пропсы острова `marketplace-funnel` из `templates/marketplace_funnel/index.html.twig`. */
export interface FunnelPageProps extends FunnelLabels {
    /** Компания, для которой открыта страница: уходит в запросы к API. */
    companyId: string;
    /** Период, когда в адресе его нет (Y-m-d): последние 30 дней по вчера, считает сервер. */
    defaultFrom: string;
    defaultTo: string;
    routes: { api: string; export: string };
}

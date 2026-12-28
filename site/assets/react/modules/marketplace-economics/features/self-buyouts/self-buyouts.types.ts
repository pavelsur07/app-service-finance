import type { components, operations } from '@/api/schema';

export type SelfBuyout = components['schemas']['SelfBuyoutResponse'];
export type SelfBuyoutPurpose = SelfBuyout['purpose'];
export type SelfBuyoutListing = components['schemas']['SelfBuyoutListingResponse'];
export type SelfBuyoutSale = components['schemas']['SelfBuyoutSaleResponse'];
export type SelfBuyoutHint = components['schemas']['SelfBuyoutHintResponse'];
export type SelfBuyoutPreviewRow = components['schemas']['SelfBuyoutPreviewRowResponse'];
export type SelfBuyoutHistory = components['schemas']['SelfBuyoutHistoryResponse'];
export type SelfBuyoutHistoryPage = operations['get_api_marketplace_economics_self_buyouts_history']['responses'][200]['content']['application/json'];
export type SelfBuyoutPage = operations['get_api_marketplace_economics_self_buyouts']['responses'][200]['content']['application/json'];
export type SelfBuyoutPreview = operations['post_api_marketplace_economics_self_buyouts_import']['responses'][200]['content']['application/json'];
export type SaveSelfBuyouts = NonNullable<operations['post_api_marketplace_economics_self_buyouts_save']['requestBody']>['content']['application/json'];
export type SaveItem = SaveSelfBuyouts['items'][number];

/** Адреса из Twig (`path()`), остров свои не собирает. */
export interface SelfBuyoutsRoutes {
    /** GET — список, POST — запись пакета, DELETE `/{id}` — удаление. */
    list: string;
    listings: string;
    /** GET `?listing_id&date` — продажи товара за день по ценам. */
    sales: string;
    /** GET `?from&to` — неотмеченные продажи, похожие на самовыкуп. */
    hints: string;
    import: string;
    /** Журнал изменений отметок: кто, когда, что. */
    history: string;
    /** Шаблон xlsx для загрузки отметок. */
    template: string;
    sku: string;
    /** Прежний отчёт «Unit — Экономика» — вкладка «По SKU». */
    legacyReport: string;
    dynamics: string;
    plProjection: string;
    quality: string;
}

/** Пропсы острова `marketplace-economics-self-buyouts` из `templates/marketplace_economics/self_buyouts.html.twig`. */
export interface SelfBuyoutsPageProps {
    companyId: string;
    /** Период списка по умолчанию (Y-m-d): 30 дней по сегодня. */
    defaultFrom: string;
    defaultTo: string;
    /** Сегодня (Y-m-d) по часам сервера: дата самовыкупа не позже. */
    today: string;
    /** Право записи «Самовыкупы»: без него — только просмотр. */
    canWrite: boolean;
    /** Заголовок `X-CSRF-Token` изменяющих запросов. */
    csrfToken: string;
    /** Код канала → подпись. */
    channelLabels: Record<string, string>;
    routes: SelfBuyoutsRoutes;
}

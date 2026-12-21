import type { components } from '@/api/schema';

export type SkuReport = components['schemas']['SkuEconomicsResponse'];
export type SkuRow = components['schemas']['SkuEconomicsRowResponse'];
export type SkuGroup = components['schemas']['SkuEconomicsGroupResponse'];
export type SkuMetrics = components['schemas']['SkuEconomicsMetricsResponse'];
/** Подписи кабинетов: id → подпись, в порядке площадка → подпись (`MarketplaceFacade::getConnectionLabels`). */
export type ConnectionLabels = SkuReport['connection_labels'];

export interface NamedRef {
    id: string;
    name: string;
}

/** Адреса из Twig (`path()`), остров свои не собирает. */
export interface SkuEconomicsRoutes {
    /** JSON отчёта и xlsx — принимают те же параметры, что адрес страницы. */
    api: string;
    export: string;
    dynamics: string;
    plProjection: string;
    quality: string;
    /** Вкладка «Самовыкупы»: отметки «N штук SKU в дату». */
    selfBuyouts: string;
    /** Прежний отчёт «Unit — Экономика». */
    legacyReport: string;
    /** Реестр листингов: там назначают категории и теги. */
    listings: string;
    /** Страница «Подключения»: там задают названия кабинетов. */
    connections: string;
}

/** Пропсы острова `marketplace-economics-sku` из `templates/marketplace_economics/sku.html.twig`. */
export interface SkuEconomicsPageProps {
    /** Период, когда в адресе его нет (Y-m-d): 30 дней по вчера, считает сервер. */
    /** Компания, для которой открыта страница: уходит в запросы к API. */
    companyId: string;
    defaultFrom: string;
    defaultTo: string;
    /** Справочники листингов компании; пустой — пилюли и группировки нет. */
    categories: NamedRef[];
    tags: NamedRef[];
    /** Код канала → подпись (`SkuEconomicsFilter::CHANNELS`). */
    channelLabels: Record<string, string>;
    /** Право «Самовыкупы»: без него — только вид «как в отчёте МП», без вкладки и переключателя. */
    selfBuyoutsAllowed: boolean;
    routes: SkuEconomicsRoutes;
}

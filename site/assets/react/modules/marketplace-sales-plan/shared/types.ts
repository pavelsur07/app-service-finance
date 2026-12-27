import type { components } from '@/api/schema';

export type Figures = components['schemas']['SalesPlanFiguresResponse'];
export type FactCell = components['schemas']['SalesPlanFactCellResponse'];
export type FactRow = components['schemas']['SalesPlanFactRowResponse'];

export interface Tag {
    id: string;
    name: string;
}

/** Общие пропсы обоих островов раздела — из `templates/marketplace_sales_plan/index.html.twig`. */
export interface SalesPlanPageProps {
    /** Компания, для которой открыта страница: уходит в запросы к API. */
    companyId: string;
    channelLabels: Readonly<Record<string, string>>;
    tags: readonly Tag[];
    /** Адреса вкладок. */
    pages: { report: string; plan: string };
}

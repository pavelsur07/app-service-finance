import type { components } from '@/api/schema';
import type { SalesPlanPageProps } from '../../shared/types';

export type PlanPage = components['schemas']['SalesPlanResponse'];
export type PlanRow = components['schemas']['SalesPlanRowResponse'];
export type PlanListing = components['schemas']['SalesPlanListingResponse'];
export type BaseMonth = components['schemas']['SalesPlanBaseMonthResponse'];
export type PlanChanges = components['schemas']['SalesPlanChangesResponse'];
export type ImportPreview = components['schemas']['SalesPlanImportPreviewResponse'];

/** Ответ «Заполнить месяц» и «Разложить по дням». */
export interface FillResult {
    month_label: string;
    listings: number;
    cells: number;
}

/** Числа — текстом, как ввёл человек: разбирает сервер. */
export interface MonthValues {
    qty: string;
    check: string;
    cost: string;
}

/** Пропсы острова `marketplace-sales-plan-plan`. */
export interface PlanPageProps extends SalesPlanPageProps {
    /** Текущий месяц, ГГГГ-ММ. */
    defaultMonth: string;
    canWrite: boolean;
    csrfToken: string;
    maxFileRows: number;
    routes: { api: string; export: string; listings: string; fill: string; import: string; apply: string };
}

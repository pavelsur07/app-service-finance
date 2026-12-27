import type { components } from '@/api/schema';
import type { SalesPlanPageProps } from '../../shared/types';

export type Report = components['schemas']['SalesPlanFactResponse'];
export type SkuOption = components['schemas']['SalesPlanSkuOptionResponse'];

/** Пропсы острова `marketplace-sales-plan-report`. */
export interface ReportPageProps extends SalesPlanPageProps {
    /** Период, когда в адресе его нет (Y-m-d): текущий месяц целиком, считает сервер. */
    defaultFrom: string;
    defaultTo: string;
    /** Сколько дней дозревает день заказа. */
    closeDays: number;
    maxDays: number;
    maxSkus: number;
    routes: { api: string; export: string; skus: string };
}

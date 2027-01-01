import type { components } from '@/api/schema';

export type Group = components['schemas']['FinancialsRequest']['groupBy'];
export type DealPage = components['schemas']['DealListResponse'];
export type DealRow = components['schemas']['DealRowResponse'];

export interface Option {
    id: string;
    label: string;
}

/** Пропсы острова из DealController::index. */
export interface DealsPageProps {
    canWrite: boolean;
    canFinanceRead?: boolean;
    canFinanceWrite?: boolean;
    types: Option[];
    statuses: Option[];
    channels: Option[];
}

import type { components } from '@/api/schema';

export type ChargeTypePage = components['schemas']['ChargeTypeListResponse'];
export type ChargeType = components['schemas']['ChargeTypeRowResponse'];

/** Итог включения или отключения над таблицей. */
export interface Notice {
    variant: 'success' | 'danger';
    text: string;
}

/** Пропсы острова из ChargeTypeController::index. */
export interface ChargeTypesPageProps {
    canWrite: boolean;
    csrfToken: string;
    costSettings?: {
        categories: { id: string; name: string; flow: string }[];
        expenseMappings: Record<string, string>;
    } | null;
}

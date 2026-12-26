import type { components } from '@/api/schema';
import type { CostSettings, ChargeType } from '../common/kinds';
export type ChargeTypePage = components['schemas']['ChargeTypeListResponse'];
export interface ChargeTypesPageProps {
    canWrite: boolean;
    csrfToken: string;
    costSettings: (CostSettings & { typeNames: Record<string, string> }) | null;
    canFinanceWrite: boolean;
}
export interface Notice {
    text: string;
    variant: 'success' | 'danger';
    undo?: ChargeType;
}

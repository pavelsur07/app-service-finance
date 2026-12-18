import type { BudgetGridProps } from '../features/budget-grid/budget-grid.types';

export type BudgetStatus = 'draft' | 'approved' | 'archived';
export type CreateMethod = 'empty' | 'copy' | 'fact';

export interface BudgetVersion {
    id: string;
    name: string;
    status: BudgetStatus;
    statusLabel: string;
    year: number;
    copiedFromId: string | null;
    updatedAt: string;
}

export interface NewVersionForm {
    name?: string;
    method?: CreateMethod;
    copyFrom?: string;
    error?: string;
    field?: 'name' | 'copyFrom' | 'form';
}

export interface VersionsPageProps {
    page: 'versions';
    year: number;
    years: number[];
    versions: BudgetVersion[];
    archived: BudgetVersion[];
    names: Record<string, string>;
    yearTotals: Record<string, string> | null;
    canWrite: boolean;
    isOwner: boolean;
    hasLastYearFact: boolean;
    newForm: NewVersionForm | null;
    newVersionId: string;
    createToken: string | null;
    statusTokens: Record<string, string>;
}

export interface VersionPageProps extends BudgetGridProps {
    page: 'version';
    version: BudgetVersion;
    statusToken: string | null;
    renameUrl: string;
}

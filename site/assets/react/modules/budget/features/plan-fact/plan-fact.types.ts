import type { BudgetVersion } from '../../shared/budget-page.types';
import type { BudgetRowType, BudgetValueFormat } from '../budget-grid/budget-grid.types';

export type Metric = 'plan' | 'fact' | 'diff' | 'percent';
export type Show = Metric | 'all';
export type Period = 'month' | 'quarter';
export type Layout = 'rows' | 'columns';

export interface PlanFactCell {
    plan: string;
    fact: string | null;
    diff: string | null;
    percent: string | null;
    significant: boolean;
}
export interface PlanFactColumn {
    key: string;
    kind: Period | 'ytd' | 'year';
    state: 'closed' | 'current' | 'future' | 'partial';
    months: string[];
}
export interface PlanFactRow {
    id: string;
    code: string | null;
    name: string;
    level: number;
    type: BudgetRowType;
    format: BudgetValueFormat;
    cells: Record<string, PlanFactCell>;
}
export interface FilterOption {
    id: string;
    name: string;
    selected: boolean;
    level?: number;
    system?: boolean;
}
export interface PlanFactPageProps {
    page: 'plan-fact';
    year: number;
    years: number[];
    versions: BudgetVersion[];
    archived: BudgetVersion[];
    version: BudgetVersion | null;
    hasApproved: boolean;
    show: Show;
    layout: Layout;
    period: Period;
    view: { rows: PlanFactRow[]; warnings: string[]; thresholdPercent: number } | null;
    periodColumns: PlanFactColumn[];
    ytd: PlanFactColumn | null;
    projectOptions: FilterOption[];
    centerOptions: FilterOption[];
    projectLabel: string;
    centerLabel: string;
    filterQuery: { projects?: string[]; centers?: string[] };
    reportLinkable: boolean;
    reportLinks: Record<string, string>;
}

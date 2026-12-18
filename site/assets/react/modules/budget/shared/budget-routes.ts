export const BUDGET_INDEX = '/finance/budget';
export const BUDGET_PLAN_FACT = `${BUDGET_INDEX}/plan-fact`;
export const BUDGET_CREATE = `${BUDGET_INDEX}/versions`;

export const versionUrl = (id: string): string => `${BUDGET_CREATE}/${encodeURIComponent(id)}`;
export const yearUrl = (year: number): string => `${BUDGET_INDEX}?year=${year}`;

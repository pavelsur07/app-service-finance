import { apiFetch } from '@/api/client';
import type { Period } from './accountBalances.types';
export const API = '/api/cash/account-balances';
export const accountsPage = '/accounts/';
export const balancesPage = '/finance/reports/account-balances-structured';
export const operationsPage = '/finance/cash-transactions/';
export const dailyUrl = (id: string, query: string): string => API + '/' + id + '/daily' + query;
export const exportUrl = (query: string): string => API + '/export' + query;
export function recalculateBalances(period: Period, csrfToken: string, signal: AbortSignal): Promise<void> {
    return apiFetch<void>(API + '/recalculate', { method: 'POST', body: period, csrfToken, signal });
}

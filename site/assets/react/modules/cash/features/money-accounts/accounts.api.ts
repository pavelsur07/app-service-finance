import { apiFetch } from '@/api/client';
import type { components } from '@/api/schema';
export type Accounts = components['schemas']['MoneyAccountsResponse'];
export type Account = Accounts['accounts'][number];
export interface Props {
    types: Record<string, string>;
    currencies: string[];
    csrfToken: string;
    canWrite: boolean;
    create: boolean;
    editId: string | null;
}
export const list = '/accounts/';
export const report = '/finance/reports/account-balances-structured';
export const api = '/api/cash/accounts';
export function save(id: string | null, body: object, csrfToken: string, signal: AbortSignal): Promise<void> {
    return apiFetch(id ? api + '/' + id : api, { method: id ? 'PUT' : 'POST', body, csrfToken, signal });
}
export function changeStatus(account: Account, csrfToken: string, signal: AbortSignal): Promise<void> {
    return apiFetch(api + '/' + account.id + (account.closed ? '/reopen' : '/close'), { method: 'POST', csrfToken, signal });
}

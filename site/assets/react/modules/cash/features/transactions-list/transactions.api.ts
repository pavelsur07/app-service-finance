import { apiFetch } from '@/api/client';
import type { PickerItem } from '@/react/shared/filters/ListPicker';
import type { Assigned, Assignment, Found, AutoRuleApplyResult, AutoRulePreview, AutoRuleSuggestionDecision, AutoRuleSuggestionDecisionResult, CreateFromResult, TransactionPage } from './transactions.types';

const API_CASH = '/api/cash';
export const API_COUNTERPARTY_SEARCH = '/api/counterparties/search';

/** Страницы легаси-слоя, на которые ведут ссылки острова. */
export const ROUTES = {
    index: '/finance/cash-transactions/',
    export: '/finance/cash-transactions/export',
    newTransaction: '/finance/cash-transactions/new',
    newTransfer: '/finance/cash-transfers/new',
    import1c: '/cash/import/bank1c',
    importFile: '/cash/import/file',
    mcpDrafts: '/finance/cash-transactions/mcp-drafts',
    review: '/finance/cash-transactions/review',
    edit: (id: string): string => `/finance/cash-transactions/${id}/edit`,
    splits: (id: string): string => `/finance/cash-transactions/${id}/splits`,
    transfer: (id: string): string => `/finance/cash-transfers/${id}`,
    newRuleFrom: (id: string): string => `/cash-transaction-auto-rules/new?fromTransaction=${encodeURIComponent(id)}`,
};

/** Вкладки раздела — как `transaction/_tabs.html.twig`. */
export const TABS = [
    { label: 'Все', href: ROUTES.index, active: true },
    { label: 'История', href: '/cash/transactions/audit', active: false },
    { label: 'Удалённые', href: '/finance/cash-transactions/deleted', active: false },
    { label: 'Авто-правило применено', href: '/finance/cash-transactions/auto-rule-apply', active: false },
    { label: 'Проверка', href: ROUTES.review, active: false },
] as const;

export function fetchTransactions(search: string, signal: AbortSignal): Promise<TransactionPage> {
    return apiFetch<TransactionPage>(`${API_CASH}/transactions${search}`, { signal });
}

interface CounterpartyRow {
    id: string;
    name: string;
    displayName: string | null;
    inn: string | null;
}

export async function searchCounterparties(query: string, signal: AbortSignal): Promise<PickerItem[]> {
    const rows = await apiFetch<CounterpartyRow[]>(`${API_COUNTERPARTY_SEARCH}?q=${encodeURIComponent(query)}`, { signal });

    return rows.map((row) => ({ id: row.id, label: row.displayName || row.name, hint: row.inn ?? '' }));
}

/** Изменяющие запросы: токен `cash_api` в X-CSRF-Token. */
export function cashApi(csrfToken: string) {
    const post = <T>(url: string, body?: unknown): Promise<T> => apiFetch<T>(`${API_CASH}${url}`, { method: 'POST', body, csrfToken });

    return {
        remove: (id: string): Promise<void> => apiFetch<void>(`${API_CASH}/transactions/${id}`, { method: 'DELETE', csrfToken }),
        assign: (body: Assignment): Promise<Assigned> => post('/transactions/assign', body),
        restore: (ids: string[]): Promise<{ restored: number }> => post('/transactions/restore', { ids }),
        ids: (search: string, signal: AbortSignal): Promise<Found> => apiFetch<Found>(`${API_CASH}/transactions/ids${search}`, { signal }),
        bulkRemove: (ids: string[]): Promise<{ deleted: number }> => post('/transactions/bulk-delete', { ids }),
        acceptSuggestion: (id: string): Promise<{ outcome: 'accepted' | 'stale' }> => post(`/ai-suggestions/${id}/accept`),
        dismissSuggestion: (id: string): Promise<void> => post(`/ai-suggestions/${id}/dismiss`),
        autoRulePreview: (id: string): Promise<AutoRulePreview> => apiFetch<AutoRulePreview>(`${API_CASH}/transactions/${id}/auto-rule`),
        applyAutoRule: (id: string, ruleId: string, confirmation: string): Promise<AutoRuleApplyResult> => post(`/transactions/${id}/auto-rule`, { rule_id: ruleId, confirmation }),
        decideRuleSuggestion: (id: string, ruleId: string, decision: AutoRuleSuggestionDecision): Promise<AutoRuleSuggestionDecisionResult> => post(
            `/transactions/${id}/auto-rule/suggestions/${ruleId}`, decision,
        ),
        createFrom: (id: string, confirmed: boolean): Promise<CreateFromResult> => post(`/transactions/${id}/create-from`, { confirmed }),
    };
}

export type CashApi = ReturnType<typeof cashApi>;

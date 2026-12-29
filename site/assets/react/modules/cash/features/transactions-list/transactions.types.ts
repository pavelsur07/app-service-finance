import type { components, operations } from '@/api/schema';
import type { PickerItem } from '@/react/shared/filters/ListPicker';
import type { CategoryRef, NamedRef } from './filters';

export type TransactionRow = components['schemas']['CashTransactionRowResponse'];
export type TransactionPage = components['schemas']['CashTransactionListResponse'];
export type AutoRulePreview = components['schemas']['CashAutoRulePreviewResponse'];
export type AutoRuleSuggestion = AutoRulePreview['suggestions'][number];
export type AutoRuleSuggestionDecision = components['schemas']['CashAutoRuleSuggestionDecisionRequest'];
export type AutoRuleSuggestionDecisionResult = operations['post_api_cash_auto_rule_suggestion_decide']['responses'][200]['content']['application/json'];

export type AutoRuleApplyResult = operations['post_api_cash_transaction_auto_rule_apply']['responses'][200]['content']['application/json'];

export interface CreateFromResult {
    needs_confirmation?: boolean;
    warning_message?: string;
    redirect?: string;
    success?: boolean;
    flash?: string;
    /** Созданный документ. */
    document_id?: string;
}

/** Пропсы острова `cash-transactions` из `templates/transaction/index.html.twig`. */
export interface TransactionsPageProps {
    /** CSRF-токен `cash_api` для изменяющих `/api/cash/*`. */
    csrfToken: string;
    canWrite: boolean;
    projectPairs: { project_id: string; center_id: string; label: string }[];
    accounts: NamedRef[];
    /** Дерево статей ДДС по порядку, с уровнем. */
    categories: CategoryRef[];
    currencies: string[];
    /** До ввода в поиске контрагента: применённый (даже архивный) и первые 20 по алфавиту. */
    counterparties: PickerItem[];
    /** «Проверьте статьи ДДС за …» — месяц просроченной проверки или null. */
    reviewOverdueLabel: string | null;
}

export interface Notice {
    undo?: () => void;
    variant: 'success' | 'warning' | 'danger';
    text: string;
}

export type Assignment = components['schemas']['CashTransactionAssignRequest'];
export type Assigned = operations['post_api_cash_transaction_assign']['responses'][200]['content']['application/json'];
export type Found = operations['get_api_cash_transaction_ids']['responses'][200]['content']['application/json'];
export type Target = NonNullable<Found['items']>[number];
export type Value = Assignment['items'][number]['value'];

import type { components } from '@/api/schema';

type Schemas = components['schemas'];

export type CashState = Schemas['BalanceCashState'];
export type CashView = Schemas['BalanceCashView'];
export type CashGroup = Schemas['BalanceCashGroup'];
export type CashAccount = Schemas['BalanceCashAccount'];
export type ActiveRule = Schemas['BalanceCashActiveRule'];
export type CashOperation = Schemas['BalanceCashOperation'];
export type CashPart = Schemas['BalanceCashPart'];
export type CashRules = Schemas['BalanceCashRules'];
export type CashRule = Schemas['BalanceCashRule'];
export type Reconciliation = Schemas['BalanceCashReconciliation'];
export type ReconciledAccount = Schemas['BalanceCashReconciledAccount'];
export type PresetPreview = Schemas['BalanceCashPresetPreview'];
export type AssignRequest = Schemas['BalanceCashAssignRequest'];
export type Assigned = Schemas['BalanceCashAssigned'];
export type RuleChange = Schemas['BalanceCashRuleChange'];
export type AccrualView = Schemas['BalanceAccrualView'];
export type AccrualRule = Schemas['BalanceAccrualRule'];
export type AccrualTransfer = Schemas['BalanceAccrualTransfer'];
export type Scope = AssignRequest['scope'];

export type CashTab = 'todo' | 'rules' | 'accruals' | 'rec';
export type RuleFilter = 'all' | 'none' | 'exceptions';

export interface CashUrl {
    tab: CashTab;
    filter: RuleFilter;
    search: string;
    /** Дата сверки; пусто — сегодня. */
    through: string;
    /** Одна операция ДДС над списком. */
    source: string;
}

/** Деньги книги: знаки после запятой и символ. */
export interface Money {
    digits: number;
    symbol: string;
}

import type { operations } from '@/api/schema';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { toDecimal } from './card';
import type { Body } from './dealCard.api';

export function financialBody(values: Iterable<[string, FormDataEntryValue]>): Body {
    const body: Body = {};
    const categories: Record<string, string> = {};
    for (const [key, raw] of values) {
        const value = String(raw).trim();
        if (key.startsWith('expenseCategory.')) {
            categories[key.slice('expenseCategory.'.length)] = value;
            continue;
        }
        body[key] = (['amount', 'gross', 'inputVat', 'deductibleVat', 'confirmedCost'].includes(key) ? toDecimal(value) : value) || null;
    }
    if (Object.keys(categories).length) body.expenseCategories = categories;
    return body;
}

export function reversalDates(recognized: string, debt: string): string {
    return 'Выручка отменена ' + formatDateRu(recognized) + '. Долг снят ' + formatDateRu(debt) + '.';
}

export interface Summary {
    id: string;
    customer: string | null;
    number: string;
    contract_number: string | null;
    gross: string;
    received: string;
    remaining: string;
    inflow: string;
    revenue: string;
    cost: string;
    profit: string;
    marginPercent: string | null;
    debt: string;
    advance: string;
    overdue: string;
    vat: string;
    advance_vat: string;
    offset_vat: string;
    input_vat: string;
    deductible: string;
    preliminary: boolean;
    allocated_cost: string;
    source_cost: string;
    date_difference: boolean;
    pending_vat: string;
    missing_vat_terms: boolean;
    possible_duplicate: boolean;
    profit_variance: string | null;
    cost_variance: string | null;
    planned: string | null;
    planned_profit: string | null;
    planned_revenue: string | null;
    estimated_profit: string | null;
    sale: string | null;
}

export interface Choice { id: string; name: string }
export type CostPage = operations['get_api_deal_cost_sources']['responses'][200]['content']['application/json'];
export type ExpenseLine = Omit<CostPage['items'][number], 'available'>;

export function reviewNotes(row: Summary): string[] {
    const notes = [];
    if (row.missing_vat_terms) notes.push('Проверьте условия НДС по позициям');
    if (row.possible_duplicate) notes.push('Есть ручные расходы с одинаковыми типом, датой и суммой');
    if (row.date_difference) notes.push('Даты расхода в ОПиУ и сделке различаются');
    return notes;
}

export interface FinancialCard {
    allocations: (ExpenseLine & {
        id: string; recognized_on: string | null; detached_at: string | null; reason: string | null;
    })[];
    summary: Summary;
    choices?: {
        members: { id: string; label: string }[];
        projects: Choice[];
        pairs: { projectDirectionId: string; responsibilityCenterId: string; responsibilityCenterName: string }[];
        categories: (Choice & { flow: string })[];
        expenseMappings: Record<string, string>;
        cashCategories: Choice[];
        receipts: { id: string; occurred_at: string; amount: string }[];
    };
    terms: {
        contract_number: string | null;
        contract_date: string | null;
        planned_date: string | null;
        payment_terms: string | null;
        comment: string | null;
        manager_id: string | null;
        project_id: string | null;
        center_id: string | null;
        version: number;
    } | null;
    payments: {
        id: string; paid_at: string; cash_id: string; gross: string; advance_vat: string;
        detached_at: string | null; detach_reason: string | null;
    }[];
    schedule: {
        id: string; planned_at: string; gross: string; category_id: string;
        calendar: { status: string; expected_at: string | null; amount: string; currency: string | null; counterparty_id: string; cashflow_category_id: string } | null;
    }[];
    sales: {
        id: string; kind: string; number: string; gross: string; vat: string;
        signed_at: string; recognized_at: string; tax_date: string; due_date: string;
        finance_id: string; cost_document_id: string | null; cancelled_at: string | null;
        cancellation_reason: string | null; debtCancelledOn: string | null;
    }[];
}

/** Обе суммы из NUMERIC с двумя знаками после точки. */
export function paidLabel(received: string, gross: string): string {
    const paid = BigInt(received.replace('.', ''));
    const due = BigInt(gross.replace('.', ''));
    if (paid === 0n) return 'Не оплачено';
    if (paid > due) return 'Переплата';
    return paid === due ? 'Оплачено' : 'Частично';
}

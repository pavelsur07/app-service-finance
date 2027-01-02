import type { ReferenceItem } from '@/react/shared/reference-picker/model';
import type { operations } from '@/api/schema';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { toDecimal } from './card';
import type { Body } from './dealCard.api';

export function financialBody(values: Iterable<[string, FormDataEntryValue]>): Body {
    const body: Body = {};
    const maps: Record<string, Record<string, string>> = {};
    for (const [key, raw] of values) {
        const value = String(raw).trim();
        if (key === 'increase') {
            body.increase = value === 'true';
            continue;
        }
        const [field, id] = key.split('.');
        if (id && ['saleAmounts', 'advances', 'expenseCategory', 'quantities', 'lineAmounts', 'costAmounts', 'costItems'].includes(field)) {
            const group = field === 'expenseCategory' ? 'expenseCategories' : field;
            if (value) (maps[group] ??= {})[id] = ['costItems', 'expenseCategories'].includes(group) ? value : toDecimal(value);
            continue;
        }
        body[key] = (['amount', 'gross', 'inputVat', 'deductibleVat', 'confirmedCost'].includes(key) ? toDecimal(value) : value) || null;
    }
    return { ...body, ...maps };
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
    adjustment: string;
    adjusted_realized: string;
    refund_due: string;
    refunded: string;
    refund_vat: string;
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
    realized: string;
    unrealized: string;
    unrecognized_cost: string;
    unallocated: string;
    completion: string | null;
}

export interface Choice { id: string; name: string }
export type CostPage = operations['get_api_deal_cost_sources']['responses'][200]['content']['application/json'];
export type ExpenseLine = Omit<CostPage['items'][number], 'available'>;

export function reviewNotes(row: Summary): string[] {
    const notes = [];
    if (row.refund_due && row.refund_due !== '0.00') notes.push('К возврату покупателю ' + row.refund_due + ' ₽');
    if (row.missing_vat_terms) notes.push('Проверьте условия НДС по позициям');
    if (row.possible_duplicate) notes.push('Есть ручные расходы с одинаковыми типом, датой и суммой');
    if (row.date_difference) notes.push('Проверьте даты признания расходов и распределения поступлений');
    if (row.unallocated && row.unallocated !== '0.00') notes.push('Есть нераспределённая оплата');
    return notes;
}

export interface Breakdown {
    gross: string;
    net: string;
    cost: string;
    manual: string;
    version: string;
    lines: Record<string, { qty: string; gross: string; vat: string }>;
    charges: Record<string, { amount: string; item: string | null }>;
    sources: Record<string, { amount: string; item: string | null }>;
}

interface ContractSnapshot {
    terms: FinancialCard['terms'];
    gross: string;
    plannedVat: string | null;
    items: Record<string, {gross: string; vat: string | null}>;
    protectedSales?: string[];
}

export interface FinancialCard {
    amendments: {
        id: string; version: number; signed_at: string; number: string; reason: string;
        previous: ContractSnapshot; current: ContractSnapshot;
    }[];
    corrections: {
        id: string; sale_id: string; signed_at: string; number: string; finance_id: string | null;
        reason: string; gross: string; vat: string; payable: string; available: string; credit_used: string;
        lines: Record<string, {gross: string; vat: string; rate: number | null}>;
    }[];
    refunds: {
        id: string; cash_id: string; payment_id: string | null; correction_id: string | null;
        paid_at: string; gross: string; vat: string; reason: string;
    }[];
    allocations: (ExpenseLine & {
        id: string; recognized_on: string | null; detached_at: string | null; reason: string | null;
    })[];
    summary: Summary;
    choices?: {
        members: { id: string; label: string }[];
        projects: (Choice & { selectable?: boolean })[];
        pairs: { projectDirectionId: string; responsibilityCenterId: string; responsibilityCenterName: string }[];
        categoryTree?: ReferenceItem[];
        categories: (Choice & { flow: string })[];
        expenseMappings: Record<string, string>;
        cashCategories: Choice[];
        outflows: { id: string; occurred_at: string; amount: string }[];
        receipts: { id: string; occurred_at: string; amount: string; available: string }[];
        paymentTargets: { id: string; number: string; title: string | null; sale_id: string | null; sale_number: string | null; recognized_at: string | null; due: string | null }[];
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
        available: string | null; protected?: boolean;
        assigned_at: string; reassigned: string; distribution_version: string | null;
        shares: { id: string; number: string; amount: string; unallocated: string; offsets: { number: string; amount: string }[] }[];
        unallocated: string; detached_at: string | null; detach_reason: string | null;
    }[];
    schedule: {
        id: string; planned_at: string; gross: string; category_id: string;
        calendar: { status: string; expected_at: string | null; amount: string; currency: string | null; counterparty_id: string; cashflow_category_id: string } | null;
    }[];
    sales: {
        id: string; kind: string; number: string; gross: string; vat: string;
        signed_at: string; recognized_at: string; tax_date: string; due_date: string;
        finance_id: string; cost_document_id: string | null; cancelled_at: string | null;
        applied: string; outstanding: string | null; breakdown: Breakdown | null;
        cancellation_reason: string | null; debtCancelledOn: string | null;
    }[];
}

/** Обе суммы из NUMERIC с двумя знаками после точки. */
export function paidLabel(received: string, gross: string, unallocated = '0.00', adjustment = '0.00', refundDue = '0.00'): string {
    if (units(refundDue, 2) > 0n) return 'К возврату';
    const paid = BigInt(received.replace('.', '')) - BigInt(unallocated.replace('.', ''));
    const due = units(gross, 2) + units(adjustment, 2);
    if (paid === 0n && due === 0n && adjustment !== '0.00') return 'Расчёты закрыты';
    if (paid === 0n) return 'Не оплачено';
    if (paid > due) return 'Переплата';
    return paid === due ? 'Оплачено' : 'Частично';
}

export const units = (value: string, digits: number): bigint => {
    const [whole, fraction = ''] = value.split('.');
    return BigInt(whole + fraction.padEnd(digits, '0'));
};
export const decimal = (value: bigint, digits: number): string => {
    const text = value.toString().padStart(digits + 1, '0');
    return text.slice(0, -digits) + '.' + text.slice(-digits);
};

export function paymentBalance(available: string, values: Record<string, string>, debts: Record<string, string>): {
    total: string; left: string; error: string;
} {
    let total = 0n;
    let error = '';
    for (const [name, raw] of Object.entries(values)) {
        const amount = toDecimal(raw);
        if (!amount) continue;
        if (!/^\d{1,16}(?:\.\d{1,2})?$/.test(amount) || units(amount, 2) === 0n) {
            error = 'Укажите положительную сумму с точностью до копейки или очистите поле.';
            break;
        }
        const value = units(amount, 2);
        const [kind, id] = name.split('.');
        if (kind === 'saleAmounts' && (!debts[id] || value > units(debts[id], 2))) {
            error = 'Сумма по акту превышает долг. Проверьте назначение.';
        }
        total += value;
    }
    const left = units(available, 2) - total;
    if (!error && total === 0n) error = 'Укажите сумму по акту или аванс по сделке.';
    if (!error && left < 0n) error = 'Сумма назначений превышает доступный остаток.';
    return { total: decimal(total, 2), left: left < 0n ? '-' + decimal(-left, 2) : decimal(left, 2), error };
}

export function amountRemainder(total: string, amounts: string[]): string {
    return decimal(amounts.reduce((left, amount) => left - units(amount, 2), units(total, 2)), 2);
}

export function lineRemainder(item: { id: string; qty: string; amount: string }, posted: Breakdown['lines'][]): { qty: string; amount: string } {
    let qty = units(item.qty, 12);
    let gross = units(item.amount, 2);
    for (const lines of posted) {
        const line = lines[item.id];
        if (!line) continue;
        qty -= units(line.qty, 12);
        gross -= units(line.gross, 2);
    }
    return { qty: decimal(qty, 12).replace(/\.?0+$/, ''), amount: decimal(gross, 2) };
}

export function costRecognition(id: string, sales: {
    number: string; recognized_at: string; cancelled_at: string | null; breakdown: Pick<Breakdown, 'sources'> | null;
}[]): { number: string; date: string; amount: string }[] {
    return sales.flatMap(sale => {
        const amount = sale.breakdown?.sources[id]?.amount;
        return !sale.cancelled_at && amount && amount !== '0.00' ? [{ number: sale.number, date: sale.recognized_at, amount }] : [];
    });
}

export function amendmentBody(values: Iterable<[string, FormDataEntryValue]>, previous: Record<string, string | null>, remaining: Record<string, string>): Body {
    const changes: Record<string, string> = {};
    const remainingAmounts: Record<string, string> = {};
    const expectedRemaining: Record<string, string> = {};
    const body: Body = {};
    for (const [key, raw] of values) {
        const [group, id] = key.split('.');
        const value = String(raw).trim();
        if (group === 'changes') {
            const original = (previous[id] ?? '').replace(/\r\n?/g, '\n');
            if (value !== original.trim()) changes[id] = value;
        } else if (group === 'remainingAmounts') {
            if (value) {
                remainingAmounts[id] = toDecimal(value);
                expectedRemaining[id] = remaining[id];
            }
        } else body[key] = value;
    }
    if (Object.keys(changes).length) body.changes = changes;
    if (Object.keys(remainingAmounts).length) Object.assign(body, { remainingAmounts, expectedRemaining });
    return body;
}

export function excessAdvance(row: Pick<Summary, 'received' | 'unallocated' | 'refund_due' | 'gross' | 'adjustment'>): string {
    const excess = units(row.received, 2) - units(row.unallocated, 2) - units(row.refund_due, 2)
        - units(row.gross, 2) - units(row.adjustment, 2);
    return excess > 0n ? decimal(excess, 2) : '0.00';
}

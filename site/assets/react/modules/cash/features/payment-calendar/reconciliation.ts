import type { operations } from '@/api/schema';
import type { Direction } from './calendar';

type Request = operations['post_api_cash_payment_calendar_reconcile']['requestBody']['content']['application/json'];
export type Decisions = NonNullable<Request['decisions']>;
export type Choice = Decisions[string] | 'skip';
export const labels = {
    exact: 'Точное совпадение',
    probable: 'Возможная оплата',
    ambiguous: 'Несколько вариантов',
    missing: 'Нет совпадений',
};
export interface Pair {
    key: string;
    plan: string;
    transaction: string | null;
    kind: keyof typeof labels;
}
export interface Row extends Pair {
    direction: Direction;
    date: string;
    currency: string;
    amount: string;
    article: string;
    comment?: string | null;
    party: string | null;
    account: string | null;
    paid: string | null;
    actual: string | null;
    actualAccount: string | null;
    actualArticle: string | null;
    actualParty: string | null;
}
export function totals(rows: Pair[]) {
    const counts = { exact: 0, probable: 0, ambiguous: 0, missing: 0 };
    const seen = new Set<string>();
    for (const row of rows) {
        if (!seen.has(row.plan)) counts[row.kind]++;
        seen.add(row.plan);
    }
    return counts;
}
export function defaults(rows: Pair[]): Decisions {
    return Object.fromEntries(rows.filter((r) => r.kind === 'exact').slice(0, 100).map((r) => [r.key, 'auto']));
}
export function selectPair(rows: Pair[], selected: Decisions, row: Pair, choice: Choice): Decisions {
    const next = { ...selected };
    if (choice === 'confirm' || choice === 'auto') {
        for (const other of rows) {
            if ((other.plan === row.plan || other.transaction === row.transaction) && next[other.key] !== 'reject') {
                delete next[other.key];
            }
        }
    }
    if (choice === 'skip') delete next[row.key];
    else next[row.key] = choice;
    return next;
}

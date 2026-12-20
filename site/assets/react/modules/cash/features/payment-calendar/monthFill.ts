import { dateOf, shift } from './calendar';
import type { Direction, Gap } from './calendar';
interface Entry {
    key: string;
    date: string;
    amount: string;
    account: string | null;
    until?: string;
    selected: boolean;
    blocked: null | { reason: string; date: string; id: string | null };
}
export interface Suggestion extends Entry {
    type: Direction;
    currency: string;
    article: string;
    party: string | null;
    purpose?: string | null;
    months: number;
    stale: boolean;
    outlier: boolean;
    confidence: 'high' | 'medium' | 'low';
    frequency: 'monthly' | 'weekly' | 'once';
    history: { amount: string; date: string }[];
}
export interface Suggestions {
    items: Suggestion[];
    accounts: { id: string; currency: string; name: string }[];
}
export interface Projection {
    currencyClosing: Record<string, string>;
    accountClosing: Record<string, { amount: string; name: string; currency: string }>;
    opening: string;
    closing: string;
    inflow: string;
    outflow: string;
    minimum: { date: string; amount: string };
    gap: Gap | null;
    accountGaps: Record<string, Gap>;
    currencyGaps: Record<string, Gap>;
    excluded: string[];
}
export interface Review {
    before: Projection;
    after: Projection;
    count: number;
    review: string;
}
export interface Receipt {
    created: number;
    undo: string;
}
export function monthEnd(month: string): string {
    const date = dateOf(month + '-01');
    date.setUTCMonth(date.getUTCMonth() + 1, 0);
    return date.toISOString().slice(0, 10);
}
export function moveWeekend(day: string): string {
    if (day.length !== 10) return day;
    const weekday = dateOf(day).getUTCDay();
    const next = shift(day, weekday === 6 ? 2 : weekday === 0 ? 1 : 0);
    return next.slice(0, 7) === day.slice(0, 7) ? next : day;
}
export function selection(items: Entry[]) {
    return items
        .filter((item) => item.selected && !item.blocked)
        .map(({ key, date, amount, account, until }) => ({
            key,
            date,
            amount: amount.trim().replace(',', '.'),
            account,
            until,
        }));
}

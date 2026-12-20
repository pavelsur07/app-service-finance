import { formatDecimal } from '@/react/shared/format/amount';
import type { TransactionsPageProps } from '../transactions-list/transactions.types';

export interface CalendarProps extends Pick<TransactionsPageProps, 'categories' | 'canWrite' | 'csrfToken'> {
    today: string;
}
export type Direction = 'INFLOW' | 'OUTFLOW';
export interface Plan {
    id: string;
    amount: string;
    date: string;
    day: string;
    type: Direction;
    status: 'DRAFT' | 'PLANNED' | 'APPROVED' | 'PAID';
    account: string | null;
    category: string;
    article: string;
    party: string | null;
    counterparty: string | null;
    comment: string | null;
    frozen: boolean;
    series: string | null;
    matched: boolean;
    deletedOperation?: boolean;
    version: number;
    moves?: { from: string; to: string }[];
}
export interface Gap {
    start: string;
    end: string | null;
    worst: { amount: string; date: string };
}
export type Series = Record<string, string>;
export interface Timeline {
    today: string;
    plans: Plan[];
    accounts: Record<string, string>;
    foreign: boolean;
    unavailableReason?: string;
    current: string;
    opening: string;
    closing: string;
    inflow: string;
    outflow: string;
    adjustment: string;
    gap: Gap | null;
    accountGaps: Record<string, Gap | null>;
    series: Series;
    accountSeries: Record<string, Series>;
    flows: Record<string, Partial<Record<Direction, string>>>;
}
export interface View {
    start: string;
    scale: 'day' | 'week';
    rows: 'articles' | 'accounts';
    accounts: string[];
    type: Direction | 'all';
    hidePaid: boolean;
    onlyMoved: boolean;
}
export interface Period {
    from: string;
    to: string;
}
export type Preset = Partial<Pick<Plan, 'date' | 'category' | 'type' | 'account'>>;
export type Panel =
    | { kind: 'form'; preset: Preset; plan?: Plan }
    | { kind: 'detail'; plan: Plan; back?: Panel }
    | { kind: 'gap' }
    | { kind: 'group' | 'late'; items: Plan[] };
export const dateOf = (d: string): Date => new Date(d + 'T00:00:00Z');
export const shift = (d: string, n: number): string =>
    new Date(dateOf(d).getTime() + n * 86400000).toISOString().slice(0, 10);
export const monday = (d: string): string => shift(d, -((dateOf(d).getUTCDay() + 6) % 7));
export const label = (d: string, long = false): string =>
    dateOf(d)
        .toLocaleDateString('ru-RU', { day: 'numeric', month: long ? 'long' : 'short', timeZone: 'UTC' })
        .replace('.', '');
export const money = (v: string): string => formatDecimal(v, 2) + ' ₽';
export const compact = (v: string): string =>
    new Intl.NumberFormat('ru-RU', { maximumFractionDigits: Math.abs(Number(v)) >= 100000 ? 0 : 1 }).format(
        Number(v) / 1000,
    );
export function sum(values: string[]): string {
    const units = values.reduce((t, v) => t + BigInt(v.replace('.', '')), 0n);
    const digits = (units < 0n ? -units : units).toString().padStart(3, '0');
    return (units < 0n ? '-' : '') + digits.slice(0, -2) + '.' + digits.slice(-2);
}
export function settings(search: string, today: string): View {
    const q = new URLSearchParams(search),
        start = q.get('start') ?? '',
        type = q.get('type');
    return {
        start: /^\d{4}-\d\d-\d\d$/.test(start) && Number.isFinite(dateOf(start).getTime()) ? start : shift(today, -2),
        scale: q.get('scale') === 'week' ? 'week' : 'day',
        rows: q.get('rows') === 'accounts' ? 'accounts' : 'articles',
        accounts: q.getAll('accounts[]'),
        type: type === 'INFLOW' || type === 'OUTFLOW' ? type : 'all',
        hidePaid: q.get('hidePaid') === '1',
        onlyMoved: q.get('onlyMoved') === '1',
    };
}
export function serialize(v: View): string {
    const q = new URLSearchParams({ start: v.start, scale: v.scale, rows: v.rows, type: v.type });
    if (v.hidePaid) q.set('hidePaid', '1');
    if (v.onlyMoved) q.set('onlyMoved', '1');
    v.accounts.forEach((id) => q.append('accounts[]', id));
    return '?' + q.toString();
}
export function columns(v: View): Period[] {
    const week = v.scale === 'week',
        step = week ? 7 : 1,
        start = week ? monday(v.start) : v.start;
    return Array.from({ length: week ? 8 : 14 }, (_, i) => ({
        from: shift(start, i * step),
        to: shift(start, (i + 1) * step - 1),
    }));
}
export function mark(late: boolean, paid: boolean, moved: boolean): string {
    return late ? 'over' : paid ? 'paid' : moved ? 'moved' : '';
}
export const overdue = (p: Plan, today: string): boolean => p.status !== 'PAID' && p.date < today;
export const title = (p: Plan): string => p.party || p.comment || p.article;
export function status(p: Plan): string {
    return {
        DRAFT: 'Черновик',
        PLANNED: 'Запланировано',
        APPROVED: 'Согласовано',
        PAID: p.type === 'INFLOW' ? 'Получено' : 'Оплачено',
    }[p.status];
}
export function lowest(series: Series, c: Period): string {
    return Object.keys(series)
        .filter((d) => d >= c.from && d <= c.to)
        .reduce((min, d) => (Number(series[d]) < Number(series[min]) ? d : min), c.from);
}
export const contains = (c: Period, d: string): boolean => c.from <= d && c.to >= d;
export function visible(plans: Plan[], v: View, period: Period): Plan[] {
    return plans.filter(
        (p) =>
            contains(period, p.day) &&
            (v.type === 'all' || p.type === v.type) &&
            (!v.hidePaid || p.status !== 'PAID') &&
            (!v.onlyMoved || p.moves?.length),
    );
}

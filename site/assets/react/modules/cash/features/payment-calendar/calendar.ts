import { formatDecimal } from '@/react/shared/format/amount';
import type { TransactionsPageProps } from '../transactions-list/transactions.types';

export interface CalendarProps extends Pick<TransactionsPageProps, 'categories' | 'canWrite' | 'csrfToken'> {
    today: string;
}
export type Direction = 'INFLOW' | 'OUTFLOW';
export interface Plan {
    source?: string;
    currency: string;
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
    transactionId?: string | null;
    confirmed?: boolean;
    deletedOperation?: boolean;
    version: number;
    moves?: { from: string; to: string }[];
}
export interface Gap {
    start: string;
    end: string | null;
    worst: { amount: string; date: string };
}
/** План вне прогноза: отменён или это перевод между счетами. */
export interface Outside extends Pick<
    Plan,
    'id' | 'version' | 'date' | 'amount' | 'currency' | 'account' | 'article' | 'party' | 'comment'
> {
    type: Direction | 'TRANSFER';
    status: Plan['status'] | 'CANCELED';
}
export type Series = Record<string, string>;
export interface Timeline {
    today: string;
    plans: Plan[];
    outside: Outside[];
    accounts: Record<string, string>;
    currency: string;
    currencies: string[];
    rates: Record<string, { rate: string | null; date: string | null }>;
    accountCurrencies: Record<string, string>;
    currencyGaps: Record<string, Gap | null>;
    excluded: string[];
    fxDifference: string;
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
    currency: string;
    start: string;
    scale: 'day' | 'week';
    rows: 'articles' | 'accounts';
    accounts: string[];
    type: Direction | 'all';
    hidePaid: boolean;
    onlyMoved: boolean;
    status: Plan['status'] | 'all';
    text: string;
}
/** Условия, которые меняют только строки, — в исходном виде. */
export const noRowFilters: Pick<View, 'type' | 'hidePaid' | 'onlyMoved' | 'status' | 'text'> = {
    type: 'all',
    hidePaid: false,
    onlyMoved: false,
    status: 'all',
    text: '',
};
export const statusNames: Record<Plan['status'], string> = {
    DRAFT: 'Черновик',
    PLANNED: 'Запланировано',
    APPROVED: 'Согласовано',
    PAID: 'Оплачено',
};
export interface Period {
    from: string;
    to: string;
}
export type Preset = Partial<Pick<Plan, 'date' | 'category' | 'type' | 'account' | 'currency'>>;
export type Panel =
    | { kind: 'form'; preset: Preset; plan?: Plan }
    | { kind: 'detail'; plan: Plan; back?: Panel }
    | { kind: 'gap' }
    | { kind: 'outside' }
    | { kind: 'group' | 'late'; items: Plan[] };
export const dateOf = (d: string): Date => new Date(d + 'T00:00:00Z');
export const shift = (d: string, n: number): string =>
    new Date(dateOf(d).getTime() + n * 86400000).toISOString().slice(0, 10);
export const monday = (d: string): string => shift(d, -((dateOf(d).getUTCDay() + 6) % 7));
export const label = (d: string, long = false): string =>
    dateOf(d)
        .toLocaleDateString('ru-RU', { day: 'numeric', month: long ? 'long' : 'short', timeZone: 'UTC' })
        .replace('.', '');
export const unit = (code: string): string => (code === 'RUB' || code === 'ALL' ? '₽' : code);
export const money = (v: string, code = 'RUB'): string => formatDecimal(v, 2) + ' ' + unit(code);
export function equivalent(amount: string, rate: string | null): string | null {
    if (!rate) return null;
    const [whole, fraction = ''] = amount.split('.');
    const minor = BigInt(whole + fraction.padEnd(2, '0'));
    const [integer, decimals = ''] = rate.split('.');
    const scale = 10n ** BigInt(decimals.length);
    const cents = ((minor * BigInt(integer + decimals) + scale / 2n) / scale).toString().padStart(3, '0');
    return cents.slice(0, -2) + '.' + cents.slice(-2);
}
export const compact = (v: string): string =>
    Math.abs(Number(v)) < 1000
        ? formatDecimal(v, 2).replace(/,00$/, '')
        : new Intl.NumberFormat('ru-RU', { maximumFractionDigits: Math.abs(Number(v)) >= 100000 ? 0 : 1 }).format(
              Number(v) / 1000,
          ) + 'к';
export function sum(values: string[]): string {
    const units = values.reduce((t, v) => t + BigInt(v.replace('.', '')), 0n);
    const digits = (units < 0n ? -units : units).toString().padStart(3, '0');
    return (units < 0n ? '-' : '') + digits.slice(0, -2) + '.' + digits.slice(-2);
}
const isStatus = (value: string): value is Plan['status'] => Object.keys(statusNames).includes(value);
export function settings(search: string, today: string): View {
    // from, account_id — ссылки прежнего списка, сохранённые в закладках.
    const q = new URLSearchParams(search),
        start = q.get('start') ?? q.get('from') ?? '',
        account = q.get('account_id'),
        status = q.get('status') ?? '',
        currency = q.get('currency') ?? '',
        type = q.get('type');
    return {
        currency: /^[A-Z]{3}$/.test(currency) ? currency : 'ALL',
        start: /^\d{4}-\d\d-\d\d$/.test(start) && Number.isFinite(dateOf(start).getTime()) ? start : shift(today, -2),
        scale: q.get('scale') === 'week' ? 'week' : 'day',
        rows: q.get('rows') === 'accounts' ? 'accounts' : 'articles',
        accounts: account ? [account] : q.getAll('accounts[]'),
        type: type === 'INFLOW' || type === 'OUTFLOW' ? type : 'all',
        hidePaid: q.get('hidePaid') === '1' && status !== 'PAID',
        onlyMoved: q.get('onlyMoved') === '1',
        status: isStatus(status) ? status : 'all',
        text: q.get('text') ?? '',
    };
}
export function serialize(v: View): string {
    const q = new URLSearchParams({ currency: v.currency, start: v.start, scale: v.scale, rows: v.rows, type: v.type });
    if (v.hidePaid) q.set('hidePaid', '1');
    if (v.onlyMoved) q.set('onlyMoved', '1');
    if (v.status !== 'all') q.set('status', v.status);
    if (v.text) q.set('text', v.text);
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
    return p.status === 'PAID' && p.type === 'INFLOW' ? 'Получено' : statusNames[p.status];
}
/** Статус с пометкой о просрочке: согласованный платёж остаётся согласованным. */
export const state = (p: Plan, today: string): string => (overdue(p, today) ? 'Просрочено · ' : '') + status(p);
export function lowest(series: Series, c: Period): string {
    return Object.keys(series)
        .filter((d) => d >= c.from && d <= c.to)
        .reduce((min, d) => (Number(series[d]) < Number(series[min]) ? d : min), c.from);
}
export const contains = (c: Period, d: string): boolean => c.from <= d && c.to >= d;
/** Все слова запроса есть в контрагенте, статье или комментарии. */
export function matches(p: Pick<Plan, 'party' | 'article' | 'comment'>, text: string): boolean {
    const plain = (value: string): string => value.toLowerCase().replaceAll('ё', 'е');
    const source = plain([p.party, p.article, p.comment].join(' '));
    return plain(text)
        .split(/\s+/)
        .every((word) => source.includes(word));
}
export function visible(plans: Plan[], v: View, period: Period): Plan[] {
    return plans.filter(
        (p) =>
            contains(period, p.day) &&
            (v.type === 'all' || p.type === v.type) &&
            (!v.hidePaid || p.status !== 'PAID') &&
            (!v.onlyMoved || p.moves?.length) &&
            (v.status === 'all' || p.status === v.status) &&
            matches(p, v.text),
    );
}

export function groups(items: Plan[]): Plan[][] {
    const map = new Map<string, Plan[]>();
    for (const p of items) {
        const key = p.currency + p.day + p.type + String(p.status === 'PAID');
        map.set(key, [...(map.get(key) ?? []), p]);
    }
    return [...map.values()].sort((a, b) => a[0].day.localeCompare(b[0].day));
}

export function gapCandidates(data: Pick<Timeline, 'plans' | 'excluded' | 'currency' | 'rates'>): Plan[] {
    const ranked = data.plans
        .filter((p) => !data.excluded.includes(p.currency))
        .map((plan) => {
            const value =
                data.currency === 'ALL'
                    ? equivalent(plan.amount, data.rates[plan.currency]?.rate ?? null)
                    : plan.amount;
            return { plan, minor: value === null ? null : BigInt(value.replace('.', '')) };
        });
    return ranked
        .filter((x) => x.minor !== null)
        .sort((a, b) => {
            if (a.minor === null || b.minor === null || a.minor === b.minor) return 0;
            return a.minor > b.minor ? -1 : 1;
        })
        .map((x) => x.plan);
}

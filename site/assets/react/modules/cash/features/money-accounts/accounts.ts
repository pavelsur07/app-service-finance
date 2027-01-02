import type { Account } from './accounts.api';
export interface Filter {
    closed: boolean;
    q: string;
    page: number;
    limit: number;
}
export function read(search: string): Filter {
    const p = new URLSearchParams(search);
    return {
        closed: p.get('tab') === 'closed',
        q: p.get('q') ?? '',
        page: Math.max(1, Number(p.get('page')) || 1),
        limit: Number(p.get('limit')) || 50,
    };
}
export function serialize({ closed, q, page, limit }: Filter): string {
    const p = new URLSearchParams();
    if (closed) p.set('tab', 'closed');
    if (q) p.set('q', q);
    if (page > 1) p.set('page', String(page));
    if (limit !== 50) p.set('limit', String(limit));
    return p.size ? '?' + p.toString() : '';
}
export const labels = {
    name: 'Название',
    bank_name: 'Банк',
    account_number: 'Расчётный счёт',
    bic: 'БИК',
    corr_account: 'Корреспондентский счёт',
    iban: 'IBAN',
    location: 'Где хранится',
    responsible_person: 'Ответственный',
    provider: 'Сервис',
    wallet_id: 'Номер кошелька',
    opening_balance: 'Остаток на начало',
    minimum_safe_balance: 'Не должно быть меньше',
    opening_balance_date: 'На дату',
};
export type Field = keyof typeof labels;
export type Draft = Partial<Pick<Account, Field>> &
    Pick<Account, 'type' | 'currency' | 'is_default' | 'name' | 'opening_balance' | 'opening_balance_date' | 'minimum_safe_balance'>;
export function details(type: string, iban: boolean): Field[] {
    if (type === 'bank')
        return iban
            ? ['account_number', 'bic', 'bank_name', 'corr_account', 'iban']
            : ['account_number', 'bic', 'bank_name', 'corr_account'];
    return type === 'cash' ? ['location', 'responsible_person'] : ['provider', 'wallet_id'];
}
const digits: Partial<Record<Field, number>> = { account_number: 20, bic: 9, corr_account: 20 };
export function decimal(value: string): string {
    return value.replace(/\s/g, '').replace(',', '.');
}
export function payload(d: Draft, old: Draft | null = null): object {
    const extra = details(d.type, Boolean(old?.iban)).map((k) => [k, digits[k] && old?.[k] !== d[k] ? d[k]?.replace(/\s/g, '') : d[k]]);
    return {
        name: d.name,
        type: d.type,
        currency: d.currency,
        is_default: d.is_default,
        opening_balance_date: d.opening_balance_date,
        opening_balance: decimal(d.opening_balance) || '0',
        minimum_safe_balance: decimal(d.minimum_safe_balance),
        ...Object.fromEntries(extra),
    };
}
export function errors(d: Draft, old: Draft | null): Record<string, string> {
    const result: Record<string, string> = {};
    if (!d.name.trim()) result.name = 'Укажите название.';
    for (const k of details(d.type, Boolean(old?.iban))) {
        const length = digits[k],
            text = d[k]?.replace(/\s/g, '');
        if (length && text && old?.[k] !== d[k] && (!/^\d+$/.test(text) || text.length !== length))
            result[k] = 'Введите ' + length + ' цифр.';
    }
    for (const k of ['minimum_safe_balance', 'opening_balance'] as const) {
        const text = decimal(d[k]);
        if (text && (!/^-?\d+(\.\d{1,2})?$/.test(text) || (k === 'minimum_safe_balance' && text.startsWith('-'))))
            result[k] = 'Введите сумму, например 15 200,00.';
    }
    if (!d.opening_balance_date) result.opening_balance_date = 'Укажите дату.';
    return result;
}

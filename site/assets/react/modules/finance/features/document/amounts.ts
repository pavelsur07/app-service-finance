import { currencySymbol, formatDecimal } from '@/react/shared/format/amount';

/** Сумма без разрядов и с точкой, минус — любой; null — не число. */
export function parseAmount(raw: string): string | null {
    const value = raw.replace(/\s/g, '').replace('−', '-').replace(',', '.');

    return /^-?\d+(\.\d+)?$/.test(value) ? value : null;
}

/** `-1250,5` → `−1 250,50`; не число и лишние знаки остаются как введены — их покажет проверка. */
export function formatAmount(raw: string): string {
    const value = parseAmount(raw);

    return value === null || /\.\d{3,}$/.test(value) ? raw : formatDecimal(value, 2);
}

/** Копейки целым числом: сложение в float расходится на копейку. Не число — 0. */
export function kopecks(raw: string): number {
    const value = parseAmount(raw) ?? '0';
    const [whole = '0', fraction = ''] = value.replace('-', '').split('.');
    const units = Number(whole) * 100 + Number(fraction.padEnd(2, '0').slice(0, 2));

    return value.startsWith('-') ? 0 - units : units;
}

/** Копейки → десятичная строка с точкой. */
export const fromKopecks = (value: number): string => `${value < 0 ? '-' : ''}${Math.floor(Math.abs(value) / 100)}.${String(Math.abs(value) % 100).padStart(2, '0')}`;

/** Сумма со знаком валюты. */
export const money = (value: string, currency: string): string => `${formatDecimal(value, 2)}\xa0${currencySymbol(currency)}`;

/** Сумма со знаком валюты, кроме рубля: в таблицах и сверке рубль назван в заголовке. */
export const plainMoney = (value: string, currency: string): string => (currency === 'RUB' ? formatDecimal(value, 2) : money(value, currency));

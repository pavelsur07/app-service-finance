import { formatDecimal } from '@/react/shared/format/amount';

/*
 * Деньги книги — целые минимальные единицы (BigInt), в JSON строкой. Точность — по валюте книги.
 */

const NBSP = '\u00a0';

/** Минимальные единицы → десятичная строка с точкой: `-12345`, 2 → `-123.45`. */
export function toDecimal(minor: bigint, digits: number): string {
    const sign = minor < 0n ? '-' : '';
    const text = (minor < 0n ? -minor : minor).toString().padStart(digits + 1, '0');

    return digits === 0 ? sign + text : `${sign}${text.slice(0, -digits)}.${text.slice(-digits)}`;
}

/** Сумма в таблице: все знаки валюты. */
export const formatMinor = (minor: bigint, digits: number): string => formatDecimal(toDecimal(minor, digits), digits);

/** Сумма в форме: дробная часть — только когда она есть (`1 500`, `1 500,50`). */
export function formatShort(minor: bigint, digits: number): string {
    const scale = 10n ** BigInt(digits);

    return minor % scale === 0n ? formatDecimal((minor / scale).toString(), 0) : formatMinor(minor, digits);
}

/** Со знаком: `+1 500`, `−1 500`, `0`. */
export const formatSigned = (minor: bigint, digits: number): string => (minor > 0n ? '+' : '') + formatShort(minor, digits);

/** Изменение в отчёте: все знаки валюты, со знаком. */
export const formatChange = (minor: bigint, digits: number): string => (minor > 0n ? '+' : '') + formatMinor(minor, digits);

const MAX_MINOR = 9223372036854775807n;

/** Ввод пользователя → минимальные единицы. null — пусто, не число, ноль, лишние знаки или больше предела книги. */
export function parseMinor(text: string, digits: number): bigint | null {
    const match = /^(\d+)(?:[.,](\d+))?$/.exec(text.replace(/\s/g, ''));
    const fraction = match?.[2] ?? '';
    if (match === null || fraction.length > digits) {
        return null;
    }
    const minor = BigInt((match[1] ?? '') + fraction.padEnd(digits, '0'));

    return minor > 0n && minor <= MAX_MINOR ? minor : null;
}

export const withSymbol = (text: string, symbol: string): string => `${text}${NBSP}${symbol}`;

export const sum = (values: readonly bigint[]): bigint => values.reduce((total, value) => total + value, 0n);

export const abs = (value: bigint): bigint => (value < 0n ? -value : value);

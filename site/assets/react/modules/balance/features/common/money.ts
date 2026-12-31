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

export const withSymbol = (text: string, symbol: string): string => `${text}${NBSP}${symbol}`;

export const sum = (values: readonly bigint[]): bigint => values.reduce((total, value) => total + value, 0n);

export const abs = (value: bigint): bigint => (value < 0n ? -value : value);

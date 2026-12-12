/**
 * Деньги DS-Money без float — порт Twig `vf_number` / `vf_amount` (src/Twig/VfMoneyExtension.php):
 * тысячи — U+00A0, запятая, минус — U+2212, округление половины от нуля.
 */
const NBSP = ' ';
const MINUS = '−';
const SYMBOLS: Readonly<Record<string, string>> = { RUB: '₽', USD: '$', EUR: '€', GBP: '£' };

/** Код валюты → символ; незнакомый код — как есть. */
export function currencySymbol(code: string): string {
    return SYMBOLS[code.trim().toUpperCase()] ?? code;
}

/** Десятичная строка → [отрицательная, целые копейки-единицы с `decimals` знаками] с округлением. */
function round(value: string, decimals: number): { negative: boolean; units: bigint } {
    const match = /^(-?)(\d+)(?:\.(\d+))?$/.exec(value.trim());
    if (match === null) {
        throw new Error(`Некорректная сумма «${value}»`);
    }
    const fraction = (match[3] ?? '').padEnd(decimals + 1, '0');
    const scaled = BigInt((match[2] ?? '0') + fraction.slice(0, decimals + 1));
    const units = (scaled + 5n) / 10n;

    return { negative: match[1] === '-' && units > 0n, units };
}

/** Как `vf_number`: `1234567.5` → `1 234 567,50`. */
export function formatDecimal(value: string, decimals: number): string {
    const { negative, units } = round(value, decimals);
    const digits = units.toString().padStart(decimals + 1, '0');
    const whole = digits.slice(0, digits.length - decimals).replace(/\B(?=(\d{3})+(?!\d))/g, NBSP);
    const fraction = decimals > 0 ? `,${digits.slice(-decimals)}` : '';

    return (negative ? MINUS : '') + whole + fraction;
}

export interface AmountParts {
    whole: string;
    /** `,50` или пусто */
    minor: string;
    zero: boolean;
}

export interface AmountOptions {
    decimals?: number;
    /** Плюс у положительных (приходы в списке операций). */
    signed?: boolean;
    /** Обратный знак: расход, хранящийся положительной суммой. */
    negate?: boolean;
}

/** Части суммы для `<Amount>`, как `vf_amount`. */
export function splitAmount(value: string, { decimals = 2, signed = false, negate = false }: AmountOptions = {}): AmountParts {
    let decimal = value.trim();
    if (negate) {
        decimal = decimal.startsWith('-') ? decimal.slice(1) : `-${decimal}`;
    }
    const { negative, units } = round(decimal, decimals);
    const zero = units === 0n;
    let formatted = formatDecimal(decimal, decimals);
    if (signed && !zero && !negative) {
        formatted = `+${formatted}`;
    }
    const comma = formatted.indexOf(',');

    return comma === -1
        ? { whole: formatted, minor: '', zero }
        : { whole: formatted.slice(0, comma), minor: formatted.slice(comma), zero };
}

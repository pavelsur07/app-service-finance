/* Календарные даты `ГГГГ-ММ-ДД` без часового пояса браузера. */

const DAY_MS = 86_400_000;

const parts = (date: string): [number, number] => [Number(date.slice(0, 4)), Number(date.slice(5, 7)) - 1];
const toIso = (time: number): string => new Date(time).toISOString().slice(0, 10);

/** Есть ли такой день: `2026-02-30` — нет. */
export const isDate = (value: string): boolean => /^[12]\d{3}-\d{2}-\d{2}$/.test(value) && !Number.isNaN(Date.parse(value)) && toIso(Date.parse(value)) === value;

export const nextDay = (date: string): string => toIso(Date.parse(date) + DAY_MS);

export const previousDay = (date: string): string => toIso(Date.parse(date) - DAY_MS);

export const monthStart = (date: string): string => `${date.slice(0, 7)}-01`;

export const yearStart = (date: string): string => `${date.slice(0, 4)}-01-01`;

/** Последний день месяца перед месяцем даты. */
export function previousMonthEnd(date: string): string {
    const [year, month] = parts(date);

    return toIso(Date.UTC(year, month, 0));
}

/** Последний день квартала перед кварталом даты. */
export function previousQuarterEnd(date: string): string {
    const [year, month] = parts(date);

    return toIso(Date.UTC(year, month - (month % 3), 0));
}

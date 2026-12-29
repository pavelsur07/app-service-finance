import type { SplitRow } from './operation.api';
import { formatAmount, parseAmount } from './operationForm';

/** Строка разбивки в форме; `key` — постоянный ключ списка. */
export interface SplitState {
    key: number;
    categoryId: string;
    amount: string;
}

/** Копейки целым числом: сложение долей в float расходится на копейку. Не число — 0. */
export function kopecks(raw: string): number {
    const [whole = '0', fraction = ''] = (parseAmount(raw) ?? '0').split('.');

    return Number(whole) * 100 + Number(fraction.padEnd(2, '0').slice(0, 2));
}

export const fromKopecks = (value: number): string => `${value < 0 ? '-' : ''}${Math.floor(Math.abs(value) / 100)}.${String(Math.abs(value) % 100).padStart(2, '0')}`;

export const totalOf = (rows: readonly SplitState[]): number => rows.reduce((sum, row) => sum + kopecks(row.amount), 0);

/** Остаток операции — в последнюю строку; null — на неё ничего не остаётся. */
export function fillLast(rows: readonly SplitState[], target: number): SplitState[] | null {
    const last = rows[rows.length - 1];
    const rest = target - totalOf(rows.slice(0, -1));

    return last === undefined || rest <= 0 ? null : [...rows.slice(0, -1), { ...last, amount: formatAmount(fromKopecks(rest)) }];
}

export const toRows = (rows: readonly SplitState[]): SplitRow[] => rows.map((row) => ({ cashflow_category_id: row.categoryId, amount: parseAmount(row.amount) ?? row.amount }));

const values = (rows: readonly SplitState[]): string => JSON.stringify(rows.map((row) => [row.categoryId, formatAmount(row.amount)]));

/** Изменён ли набор: сравниваются статьи и суммы, а не запись суммы («5000» и «5000,00» — одно). */
export const isChanged = (rows: readonly SplitState[], initial: readonly SplitState[]): boolean => values(rows) !== values(initial);

/** Ошибка поля строки: сервер называет их `rows[0].amount`. */
export const rowError = (fields: Readonly<Record<string, string>>, index: number, name: 'amount' | 'cashflowCategoryId'): string | undefined => fields[`rows[${index}].${name}`];

/** Ошибки набора целиком — без строк, которые показаны у полей. */
export const commonErrors = (fields: Readonly<Record<string, string>>): string[] => Object.entries(fields).flatMap(([name, text]) => (/^rows\[\d+\]\.(amount|cashflowCategoryId)$/.test(name) ? [] : [text]));

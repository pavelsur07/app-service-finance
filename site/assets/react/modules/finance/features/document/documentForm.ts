import { ApiError } from '@/api/client';
import { formatAmount, fromKopecks, kopecks, parseAmount } from './amounts';
import type { Card, FormOptions, FormRequest } from './document.api';

/** Поля формы как в управляемых полях: пустая строка — не выбрано. */
export interface RowState {
    /** Постоянный ключ строки: по нему список React и ошибки. */
    key: number;
    /** Сохранённая операция; null — новая. */
    id: string | null;
    categoryId: string;
    projectId: string;
    centerId: string;
    amount: string;
    comment: string;
}

export interface DocumentState {
    date: string;
    number: string;
    type: string;
    counterpartyId: string;
    projectId: string;
    centerId: string;
    description: string;
    rows: RowState[];
}

export type Inherited = 'projectId' | 'centerId';
export type Nature = 'INCOME' | 'EXPENSE';
export type Flow = FormOptions['categories'][number]['flow'];
/** Ошибки полей: шапка — имя поля API, операция — `ключ строки.поле`. */
export type FieldErrors = Readonly<Record<string, string>>;

export const DESCRIPTION_LIMIT = 500;
export const COMMENT_LIMIT = 255;

/** Имена полей API в порядке формы. */
export const HEADER_LABELS = {
    date: 'Дата документа',
    type: 'Тип документа',
    number: 'Номер документа',
    counterpartyId: 'Контрагент',
    projectDirectionId: 'Проект',
    responsibilityCenterId: 'ЦФО',
    description: 'Описание',
} as const;
export const ROW_LABELS = {
    categoryId: 'Категория ОПиУ',
    projectDirectionId: 'Проект',
    responsibilityCenterId: 'ЦФО',
    amount: 'Сумма',
    comment: 'Описание',
} as const;

export type HeaderField = keyof typeof HEADER_LABELS;
export type RowField = keyof typeof ROW_LABELS;

export const headerFieldId = (name: HeaderField): string => `doc-${name}`;
export const rowErrorKey = (key: number, name: RowField): string => `${key}.${name}`;
export const rowFieldId = (key: number, name: RowField): string => `doc-op-${key}-${name}`;

const nextKey = (rows: readonly RowState[]): number => rows.reduce((max, row) => Math.max(max, row.key), 0) + 1;

/** Новая операция — с проектом и ЦФО шапки. */
export function addRow(state: DocumentState, amount = ''): DocumentState {
    return { ...state, rows: [...state.rows, { key: nextKey(state.rows), id: null, categoryId: '', projectId: state.projectId, centerId: state.centerId, amount, comment: '' }] };
}

/** Дубль — сразу под исходной строкой. */
export function duplicateRow(state: DocumentState, key: number): DocumentState {
    return { ...state, rows: state.rows.flatMap((row) => (row.key === key ? [row, { ...row, key: nextKey(state.rows), id: null }] : [row])) };
}

export const removeRow = (state: DocumentState, key: number): DocumentState => ({ ...state, rows: state.rows.filter((row) => row.key !== key) });

export const patchRow = (state: DocumentState, key: number, patch: Partial<RowState>): DocumentState => ({ ...state, rows: state.rows.map((row) => (row.key === key ? { ...row, ...patch } : row)) });

export function newState(options: FormOptions): DocumentState {
    return addRow({ date: options.defaultDate, number: '', type: 'OTHER', counterpartyId: '', projectId: '', centerId: '', description: '', rows: [] });
}

/** `copy` — операции копии новые: их id временные. */
export function cardState(card: Card, copy: boolean): DocumentState {
    return {
        date: card.date,
        number: card.number ?? '',
        type: card.type,
        counterpartyId: card.counterparty?.id ?? '',
        projectId: card.project?.id ?? '',
        centerId: card.responsibilityCenter?.id ?? '',
        description: card.description ?? '',
        rows: card.operations.map((operation, index) => ({
            key: index + 1,
            id: copy ? null : operation.id,
            categoryId: operation.category?.id ?? '',
            projectId: operation.project?.id ?? '',
            centerId: operation.responsibilityCenter?.id ?? '',
            amount: formatAmount(operation.amount),
            comment: operation.comment ?? '',
        })),
    };
}

/** Значение операции отличается от заполненной шапки — пометка «Изменён». */
export const isOverridden = (state: DocumentState, row: RowState, field: Inherited): boolean => state[field] !== '' && row[field] !== state[field];

/** Проект или ЦФО шапки меняется и в операциях, где стояло прежнее значение шапки; заданное вручную остаётся. */
export function changeInherited(state: DocumentState, field: Inherited, value: string, label: string): { state: DocumentState; note: string | null } {
    const total = state.rows.length;
    const applied = state.rows.filter((row) => row[field] === state[field]).length;
    const rows = state.rows.map((row) => (row[field] === state[field] ? { ...row, [field]: value } : row));
    const name = field === 'projectId' ? 'Проект' : 'ЦФО';
    const count = `${applied} из ${total} ${total % 10 === 1 && total % 100 !== 11 ? 'операции' : 'операций'}.`;
    const note = value === '' ? `${name} очищен в ${count}` : `${name} «${label}» подставлен в ${count}`;

    return {
        state: { ...state, [field]: value, rows },
        note: total === 0 || value === state[field] ? null : note + (applied < total ? ` В ${total - applied} задан вручную.` : ''),
    };
}

/** Доход или расход операции: по статье, у статьи без движения — по знаку суммы; null — статьи нет. */
export function rowNature(flow: Flow | undefined, amount: number): Nature | null {
    if (flow === 'INCOME' || flow === 'EXPENSE') {
        return flow;
    }

    return flow === undefined || amount === 0 ? null : amount > 0 ? 'INCOME' : 'EXPENSE';
}

export interface Totals {
    income: string;
    expense: string;
    result: string;
    /** Операций с суммой, но без статьи. */
    uncategorized: number;
    /** Сумма операций — для сверки с основанием, копейки. */
    sum: number;
    rows: ReadonlyMap<number, { nature: Nature | null; refund: boolean }>;
}

/**
 * Итоги по правилам регистра (DocumentPlContribution): обычный документ — модуль операции, возврат вычитается,
 * marketplace_pl — со знаком. Подсказка; истина — сервер.
 */
export function totalsOf(state: DocumentState, flows: ReadonlyMap<string, Flow>, direction: 'INFLOW' | 'OUTFLOW' | null): Totals {
    const marketplace = state.type === 'marketplace_pl';
    const refundNature = direction === null ? null : direction === 'INFLOW' ? 'EXPENSE' : 'INCOME';
    const totals = { INCOME: 0, EXPENSE: 0 };
    const rows = new Map<number, { nature: Nature | null; refund: boolean }>();
    let uncategorized = 0;
    let sum = 0;
    for (const row of state.rows) {
        const amount = kopecks(row.amount);
        const flow = flows.get(row.categoryId);
        const nature = rowNature(flow, amount);
        const refund = !marketplace && amount > 0 && flow === refundNature;
        rows.set(row.key, { nature, refund });
        sum += amount;
        if (nature === null) {
            uncategorized += amount === 0 ? 0 : 1;
        } else if (marketplace) {
            totals[nature] += nature === 'INCOME' ? amount : -amount;
        } else {
            totals[nature] += refund ? -amount : Math.abs(amount);
        }
    }

    return { income: fromKopecks(totals.INCOME), expense: fromKopecks(totals.EXPENSE), result: fromKopecks(totals.INCOME - totals.EXPENSE), uncategorized, sum, rows };
}

const orNull = (value: string): string | null => (value.trim() === '' ? null : value);

export interface RequestExtra {
    idempotencyKey?: string;
    sourceId?: string;
    version?: string;
}

export function toRequest(state: DocumentState, extra: RequestExtra): FormRequest {
    return {
        date: state.date,
        number: orNull(state.number),
        type: state.type,
        counterpartyId: orNull(state.counterpartyId),
        projectDirectionId: orNull(state.projectId),
        responsibilityCenterId: orNull(state.centerId),
        description: orNull(state.description),
        operations: state.rows.map((row) => ({
            id: row.id,
            categoryId: orNull(row.categoryId),
            amount: parseAmount(row.amount) ?? row.amount,
            projectDirectionId: orNull(row.projectId),
            responsibilityCenterId: orNull(row.centerId),
            comment: orNull(row.comment),
        })),
        idempotencyKey: extra.idempotencyKey ?? null,
        sourceId: extra.sourceId ?? null,
        version: extra.version ?? null,
    };
}

/** Та же сумма в другой записи (`100` и `100,00`) — не изменение. */
export function isDirty(state: DocumentState, initial: DocumentState): boolean {
    const comparable = (value: DocumentState): string => JSON.stringify(toRequest({ ...value, rows: value.rows.map((row) => ({ ...row, amount: formatAmount(row.amount) })) }, {}));

    return comparable(state) !== comparable(initial);
}

/** Подсказки до отправки; остальное проверяет сервер. */
export function validate(state: DocumentState): FieldErrors {
    const errors: Record<string, string> = {};
    if (state.date === '') {
        errors.date = 'Укажите дату документа.';
    }
    for (const row of state.rows) {
        const amount = parseAmount(row.amount);
        if (row.amount.trim() === '') {
            errors[rowErrorKey(row.key, 'amount')] = 'Введите сумму';
        } else if (amount === null || !/^-?\d{1,13}(\.\d{1,2})?$/.test(amount)) {
            errors[rowErrorKey(row.key, 'amount')] = 'Введите число, например 1 250,00';
        }
    }

    return errors;
}

export interface SaveFailure {
    /** Ошибка документа целиком; null — всё сказано у полей. */
    message: string | null;
    fields: FieldErrors;
    /** document_already_saved — документ с этим ключом уже есть; document_changed — открытый документ устарел. */
    conflict: 'saved' | 'changed' | null;
}

/**
 * `rows` — операции отправленного запроса: сервер называет их по номеру (`operations[1].amount`), а строки
 * после ответа могут сдвинуться. Сбой сети и 5xx не говорят, записан ли документ: повтор с тем же ключом безопасен.
 */
export function saveFailure(error: unknown, creating: boolean, rows: readonly RowState[]): SaveFailure {
    if (error instanceof ApiError && error.status >= 400 && error.status < 500) {
        const fields = Object.fromEntries(Object.entries(error.fields ?? {}).map(([name, text]) => {
            const match = /^operations\[(\d+)\]\.?(.*)$/.exec(name);
            const row = match === null ? undefined : rows[Number(match[1])];

            return [row === undefined ? name : `${row.key}.${match?.[2] ?? ''}`, text];
        }));

        return {
            message: Object.keys(fields).length > 0 ? null : error.message,
            fields,
            conflict: error.status !== 409 ? null : creating ? 'saved' : 'changed',
        };
    }

    return {
        message: creating
            ? 'Не удалось подтвердить сохранение. Повторите, не меняя данные: второй раз документ не создастся.'
            : 'Не удалось подтвердить сохранение. Проверьте связь и откройте документ заново: правки могли сохраниться.',
        fields: {},
        conflict: null,
    };
}

/** Имена полей состояния → имена полей API. */
const API_NAMES: Readonly<Record<string, string>> = { projectId: 'projectDirectionId', centerId: 'responsibilityCenterId' };

/** Исправленное поле больше не ошибка; `key` — строка операции, null — шапка. */
export function withoutErrors(failure: SaveFailure, key: number | null, patch: object): SaveFailure {
    const changed = new Set(Object.keys(patch).map((name) => (key === null ? '' : `${key}.`) + (API_NAMES[name] ?? name)));
    const fields = Object.fromEntries(Object.entries(failure.fields).filter(([name]) => !changed.has(name)));

    return Object.keys(fields).length === Object.keys(failure.fields).length ? failure : { ...failure, fields };
}

export interface SummaryLine {
    text: string;
    /** id поля; null — ошибка без поля. */
    target: string | null;
}

/** Строки сводки: общая ошибка, поля шапки, затем операции с номером строки на экране. */
export function summaryLines(failure: SaveFailure, rows: readonly RowState[]): SummaryLine[] {
    const lines: SummaryLine[] = failure.message === null ? [] : [{ text: failure.message, target: null }];
    const shown = new Set<string>();
    for (const name of Object.keys(HEADER_LABELS) as HeaderField[]) {
        const text = failure.fields[name];
        if (text !== undefined) {
            shown.add(name);
            lines.push({ text: `${HEADER_LABELS[name]}: ${text}`, target: headerFieldId(name) });
        }
    }
    rows.forEach((row, index) => {
        for (const name of Object.keys(ROW_LABELS) as RowField[]) {
            const text = failure.fields[rowErrorKey(row.key, name)];
            if (text !== undefined) {
                shown.add(rowErrorKey(row.key, name));
                lines.push({ text: `Операция ${index + 1}, ${name === 'responsibilityCenterId' ? 'ЦФО' : ROW_LABELS[name].toLowerCase().replace('опиу', 'ОПиУ')}: ${text}`, target: rowFieldId(row.key, name) });
            }
        }
    });

    // Ошибки удалённых с тех пор строк уже не важны, неизвестные поля — показываем текстом.
    return [...lines, ...Object.entries(failure.fields).flatMap(([name, text]) => (shown.has(name) || /^\d+\./.test(name) ? [] : [{ text, target: null }]))];
}

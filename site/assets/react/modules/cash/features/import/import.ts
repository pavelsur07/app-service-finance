import { ApiError } from '@/api/client';
import { errorText } from '@/react/shared/ui/Notice';
import { IMPORT_ROUTES } from './import.api';
import type { Mapping, PlanRow, StatementRow } from './import.api';

export type MappingField = keyof Mapping;

export const EMPTY_MAPPING: Mapping = { date: null, amount: null, inflow: null, outflow: null, counterparty: null, description: null, currency: null, doc_number: null };

export const MAPPING_LABELS: Readonly<Record<MappingField, string>> = {
    date: 'Дата операции',
    amount: 'Сумма (одна колонка со знаком)',
    inflow: 'Приход (отдельная колонка)',
    outflow: 'Расход (отдельная колонка)',
    counterparty: 'Контрагент',
    description: 'Назначение платежа',
    currency: 'Валюта',
    doc_number: 'Номер документа',
};

export const MAPPING_FIELDS = Object.keys(MAPPING_LABELS) as MappingField[];

/** Приход или расход отдельной колонкой важнее колонки «Сумма»: сервер её не использует. */
export const amountUnused = (mapping: Mapping): boolean => filled(mapping.inflow) || filled(mapping.outflow);

const filled = (value: string | null): boolean => value !== null && value.trim() !== '';

/** Чего не хватает для импорта; профиль можно сохранить и неполным. */
export function mappingErrors(mapping: Mapping): Partial<Record<MappingField, string>> {
    return {
        ...(filled(mapping.date) ? {} : { date: 'Укажите колонку с датой' }),
        ...(filled(mapping.amount) || amountUnused(mapping) ? {} : { amount: 'Укажите колонку суммы, прихода или расхода' }),
    };
}

/** Профиль от другого файла: колонок, которых здесь нет, в форме не будет — называем их. */
export function fitMapping(mapping: Mapping, columns: readonly string[]): { mapping: Mapping; missing: string[] } {
    const fitted: Mapping = { ...mapping };
    const missing: string[] = [];
    for (const field of MAPPING_FIELDS) {
        const column = fitted[field];
        if (column !== null && !columns.includes(column)) {
            missing.push(column);
            fitted[field] = null;
        }
    }

    return { mapping: fitted, missing: [...new Set(missing)] };
}

export type PlanAction = PlanRow['action'];

export const ACTION_LABELS: Readonly<Record<PlanAction, string>> = {
    create: 'Новые операции',
    unchanged: 'Без изменений',
    update_description: 'Обновления описаний',
    conflict: 'Конфликты',
    invalid: 'Ошибки',
};

export const ROW_LABELS: Readonly<Record<PlanAction, string>> = {
    create: 'Новая операция',
    unchanged: 'Без изменений',
    update_description: 'Обновить описание',
    conflict: 'Конфликт',
    invalid: 'Ошибка',
};

const REASONS: Readonly<Record<string, string>> = {
    ambiguous_match: 'Несколько возможных соответствий',
    counterparty_mismatch: 'Отличается контрагент',
    existing_match_exhausted: 'Операция уже сопоставлена другой строке',
    financial_mismatch: 'Отличаются финансовые реквизиты',
    invalid_row: 'Некорректные данные строки',
    possible_match: 'Возможное совпадение — проверьте реквизиты',
};

export const reasonLabel = (reason: string): string | null => REASONS[reason] ?? null;

/** Номер строки файла: сервер зовёт её `r2`. */
export const rowNumber = (rowId: string): string => rowId.replace(/^r/, '');

/** Контрагент строки выписки: получатель при расходе, плательщик в остальных случаях; у своего перевода — оба счёта. */
export function statementParty(row: StatementRow): { name: string; account: string | null } {
    if (row.direction === 'self-transfer') {
        const { payer, receiver } = row;

        return {
            name: 'Перевод между своими счетами',
            account: payer.account === null && receiver.account === null ? null : `${payer.account ?? '—'} → ${receiver.account ?? '—'}`,
        };
    }
    const side = row.direction === 'outflow' ? row.receiver : row.payer;

    return {
        name: `${side.name ?? '—'}${side.inn === null ? '' : ` (${side.inn})`}`,
        account: row.direction === 'outflow' || row.direction === 'inflow' ? side.account : null,
    };
}

export const SOURCES: Readonly<Record<string, string>> = {
    bank1c: 'Выписка 1С',
    'cash:file': 'Файл xlsx/csv',
    onec: '1С:Предприятие',
    alfa: 'Альфа-Банк',
};

/** Куда идти, когда шаг импорта не подходит к загруженному файлу (409 `cash_import_*`). */
export interface ImportProblem {
    text: string;
    /** `reload` — открыть эту же страницу заново. */
    action: { label: string; href: string } | 'reload';
}

export function importProblem(error: unknown, uploadHref: string): ImportProblem | null {
    if (!(error instanceof ApiError)) {
        return null;
    }
    switch (error.code) {
        case 'cash_import_lost':
            return { text: error.message, action: { label: 'Загрузить файл', href: uploadHref } };
        case 'cash_import_mapping_required':
            return { text: error.message, action: { label: 'Выбрать колонки', href: IMPORT_ROUTES.mapping } };
        case 'cash_import_started':
        case 'cash_import_changed':
            return { text: error.message, action: 'reload' };
        default:
            return null;
    }
}

export function uploadError(error: unknown): string {
    return error instanceof ApiError && error.status === 413 ? 'Файл слишком большой.' : errorText(error, 'Нет связи с сервером. Повторите загрузку.');
}

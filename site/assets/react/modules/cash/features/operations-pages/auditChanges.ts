import { formatDateRu } from '@/react/shared/period/periodPresets';
import { dateTimeRu } from './format';
import { directionLabel } from './runLabels';

export interface AuditChange {
    label: string;
    text: string;
}

const FIELDS: Readonly<Record<string, string>> = {
    moneyAccount: 'Счёт',
    moneyAccountId: 'Счёт',
    counterparty: 'Контрагент',
    cashflowCategory: 'Статья ДДС',
    projectDirection: 'Проект',
    responsibilityCenterId: 'ЦФО',
    direction: 'Направление',
    amount: 'Сумма',
    vatRatePercent: 'Ставка НДС, %',
    vatAmount: 'Сумма НДС',
    currency: 'Валюта',
    occurredAt: 'Дата операции',
    bookedAt: 'Дата проводки',
    description: 'Назначение',
    docType: 'Тип документа',
    docNumber: 'Номер документа',
    allocatedAmount: 'Разнесено в ОПиУ',
    deletedAt: 'Удалена',
    deleteReason: 'Причина удаления',
    splits: 'Разбивка по статьям',
    paymentPlanMatch: 'Плановый платёж',
    paymentPlanStatus: 'Статус планового платежа',
};

/** Меняются вместе с любым другим полем или дублируют автора записи — остаются в «Подробностях». */
const HIDDEN: ReadonlySet<string> = new Set(['updatedAt', 'deletedBy']);
const UUID = /^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i;

const isRecord = (value: unknown): value is Record<string, unknown> => typeof value === 'object' && value !== null && !Array.isArray(value);
const isEmpty = (value: unknown): boolean => value === null || value === undefined || value === '';

/** Значение для показа; `null` — показать нечего: ссылка на запись, снимок. */
function shown(value: unknown): string | null {
    if (isEmpty(value)) {
        return '—';
    }
    if (typeof value === 'boolean') {
        return value ? 'да' : 'нет';
    }
    if (typeof value === 'number') {
        return String(value);
    }
    if (value === 'INFLOW' || value === 'OUTFLOW') {
        return directionLabel(value);
    }
    if (typeof value === 'string') {
        // Не дата — formatDateRu вернёт строку как есть.
        return UUID.test(value) ? null : formatDateRu(value);
    }

    return isRecord(value) && typeof value.date === 'string' ? dateTimeRu(value.date).replace(' 00:00', '') : null;
}

/** Пара «было, стало»: `[a, b]` у списка полей, `{before, after}` у автоправил и плана. */
function pair(change: unknown): [unknown, unknown] | null {
    if (Array.isArray(change) && change.length === 2) {
        return [change[0], change[1]];
    }

    return isRecord(change) && 'before' in change && 'after' in change ? [change.before, change.after] : null;
}

function describePair(before: unknown, after: unknown): string {
    const [from, to] = [shown(before), shown(after)];
    if (from !== null && to !== null) {
        return `${from} → ${to}`;
    }

    return isEmpty(before) ? 'задано' : isEmpty(after) ? 'снято' : 'изменено';
}

/** Запись журнала словами. Формы `diff` — у AuditLogListener, автоправил, ИИ, разбивки и плана платежей. */
export function auditChanges(diff: Record<string, unknown> | null): AuditChange[] {
    if (diff === null) {
        return [];
    }
    const source = 'autoRules' in diff ? 'автоправило' : 'aiSuggestion' in diff ? 'ИИ' : null;
    const changes: AuditChange[] = source === null ? [] : [{ label: 'Источник', text: source }];
    for (const [field, change] of Object.entries(isRecord(diff.changes) ? diff.changes : diff)) {
        const values = HIDDEN.has(field) ? null : pair(change);
        if (values !== null) {
            // Пустой список — «ничего» только у разбивки. У ссылки `[]` — это запись: сущность легла в журнал как `{}`.
            const [before, after] = field === 'splits' ? values.map((value) => Array.isArray(value) && value.length === 0 ? null : value) : values;
            changes.push({ label: FIELDS[field] ?? field, text: describePair(before, after) });
        }
    }

    return changes;
}

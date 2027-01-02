import { ApiError } from '@/api/client';
import type { Card, FormOptions, FormRequest } from './operation.api';

/** Поля формы как в управляемых полях: пустая строка — не выбрано. */
export interface OperationState {
    occurred_at: string;
    money_account_id: string;
    direction: FormRequest['direction'];
    amount: string;
    cashflow_category_id: string;
    project_direction_id: string;
    responsibility_center_id: string;
    counterparty_id: string;
    description: string;
}

/** Имена полей в ответе 422, в порядке формы: по ним же сводка ошибок. */
export const FIELD_LABELS = {
    occurredAt: 'Дата',
    moneyAccount: 'Счёт',
    direction: 'Направление',
    amount: 'Сумма',
    cashflowCategory: 'Статья ДДС',
    projectDirection: 'Проект',
    responsibilityCenterId: 'ЦФО',
    counterpartyId: 'Контрагент',
    description: 'Описание',
} as const;

export type FieldName = keyof typeof FIELD_LABELS;
export type FieldErrors = Readonly<Record<string, string>>;

export const DESCRIPTION_LIMIT = 500;

/** Сумма без разрядов и с точкой; null — не число. */
export function parseAmount(raw: string): string | null {
    const value = raw.replace(/\s/g, '').replace(',', '.');

    return /^\d+(\.\d+)?$/.test(value) ? value : null;
}

/** `1 250,5` → `1250,50`; не число и лишние знаки остаются как введены — их покажет проверка. */
export function formatAmount(raw: string): string {
    const value = parseAmount(raw);
    if (value === null) {
        return raw;
    }
    const [whole = '', fraction = ''] = value.split('.');

    return `${whole.replace(/^0+(?=\d)/, '')},${fraction.padEnd(2, '0')}`;
}

export function newState(options: FormOptions): OperationState {
    const defaults = options.accounts.filter((account) => account.is_default);
    return {
        occurred_at: options.default_date,
        money_account_id: defaults.length === 1 ? defaults[0]?.id ?? '' : '',
        direction: 'INFLOW',
        amount: '',
        cashflow_category_id: '',
        project_direction_id: '',
        responsibility_center_id: '',
        counterparty_id: '',
        description: '',
    };
}

export function cardState(card: Card): OperationState {
    return {
        occurred_at: card.occurred_at,
        money_account_id: card.account.id,
        direction: card.direction,
        amount: formatAmount(card.amount),
        cashflow_category_id: card.category?.id ?? '',
        project_direction_id: card.project?.id ?? '',
        responsibility_center_id: card.responsibility_center?.id ?? '',
        counterparty_id: card.counterparty?.id ?? '',
        description: card.description ?? '',
    };
}

const orNull = (value: string): string | null => (value === '' ? null : value);

/** `key` — ключ повтора создания; у правки null. */
export function toRequest(state: OperationState, key: string | null): FormRequest {
    return {
        idempotency_key: key,
        occurred_at: state.occurred_at,
        money_account_id: state.money_account_id,
        direction: state.direction,
        amount: parseAmount(state.amount) ?? state.amount,
        cashflow_category_id: orNull(state.cashflow_category_id),
        project_direction_id: orNull(state.project_direction_id),
        responsibility_center_id: orNull(state.responsibility_center_id),
        counterparty_id: orNull(state.counterparty_id),
        description: orNull(state.description),
    };
}

/** Та же сумма в другой записи (`100` и `100,00`) — не изменение. */
export function isDirty(state: OperationState, initial: OperationState): boolean {
    const comparable = (value: OperationState): string => JSON.stringify(toRequest({ ...value, amount: formatAmount(value.amount) }, null));

    return comparable(state) !== comparable(initial);
}

/** Подсказки до отправки; остальное проверяет сервер. */
export function validate(state: OperationState): FieldErrors {
    const errors: Record<string, string> = {};
    if (state.occurred_at === '') {
        errors.occurredAt = 'Укажите дату операции';
    }
    if (state.money_account_id === '') {
        errors.moneyAccount = 'Выберите счёт';
    }
    const amount = parseAmount(state.amount);
    if (state.amount.trim() === '') {
        errors.amount = 'Укажите сумму';
    } else if (amount === null) {
        errors.amount = 'Введите число, например 1 250,00';
    } else if (/^[0.]*$/.test(amount)) {
        errors.amount = 'Сумма должна быть больше нуля';
    }

    return errors;
}

export interface SaveFailure {
    /** Ошибка операции целиком; null — всё сказано у полей. */
    message: string | null;
    fields: FieldErrors;
    /** Операция с этим ключом уже записана с другими данными. */
    recorded: boolean;
}

/** Сбой сети и 5xx не говорят, записана ли операция: повтор с тем же ключом безопасен. */
export function saveFailure(error: unknown, creating: boolean): SaveFailure {
    if (error instanceof ApiError && error.status >= 400 && error.status < 500) {
        const fields = error.fields ?? {};

        return { message: Object.keys(fields).length > 0 ? null : error.message, fields, recorded: error.status === 409 };
    }

    return {
        message: creating
            ? 'Не удалось подтвердить сохранение. Повторите, не меняя данные: второй раз операция не запишется.'
            : 'Не удалось подтвердить сохранение. Проверьте связь и повторите.',
        fields: {},
        recorded: false,
    };
}

/** Строки сводки: сначала общая ошибка, затем поля в порядке формы. */
export function summaryLines(failure: { message: string | null; fields: FieldErrors }): string[] {
    const known = Object.entries(FIELD_LABELS).flatMap(([name, label]) => (failure.fields[name] === undefined ? [] : [`${label}: ${failure.fields[name]}`]));
    const other = Object.entries(failure.fields).flatMap(([name, text]) => (name in FIELD_LABELS ? [] : [text]));

    return [...(failure.message === null ? [] : [failure.message]), ...known, ...other];
}

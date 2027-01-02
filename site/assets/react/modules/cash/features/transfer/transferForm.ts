import { money } from '../operation/money';
import { ApiError } from '@/api/client';
import { formatAmount, parseAmount } from '../operation/operationForm';
import type { Card, FormOptions, FormRequest } from './transfer.api';

/** Имена полей — как в ответе 422; пустая строка — не выбрано. */
export interface TransferState {
    occurredAt: string;
    sourceAccount: string;
    sourceAmount: string;
    targetAccount: string;
    targetAmount: string;
    description: string;
}

export type FieldName = keyof TransferState;
export type FieldErrors = Readonly<Partial<Record<string, string>>>;
type Accounts = FormOptions['accounts'];

/** Порядок формы: по нему же сводка ошибок. */
export const FIELD_LABELS: Readonly<Record<FieldName, string>> = {
    occurredAt: 'Дата перевода',
    sourceAccount: 'Счёт списания',
    sourceAmount: 'Сумма списания',
    targetAccount: 'Счёт поступления',
    targetAmount: 'Сумма поступления',
    description: 'Примечание',
};

export const DESCRIPTION_LIMIT = 1024;

export const currencyOf = (accounts: Accounts, id: string): string | null => accounts.find((account) => account.id === id)?.currency ?? null;

/** Счета в одной валюте: поступает ровно столько, сколько списано. */
export function sameCurrency(state: TransferState, accounts: Accounts): boolean {
    const source = currencyOf(accounts, state.sourceAccount);

    return source !== null && source === currencyOf(accounts, state.targetAccount);
}

export const targetAmountOf = (state: TransferState, accounts: Accounts): string => (sameCurrency(state, accounts) ? state.sourceAmount : state.targetAmount);

export const newState = (options: FormOptions): TransferState => ({ occurredAt: options.default_date, sourceAccount: '', sourceAmount: '', targetAccount: '', targetAmount: '', description: '' });

export const cardState = (card: Card): TransferState => ({
    occurredAt: card.occurred_at,
    sourceAccount: card.source.account.id,
    sourceAmount: formatAmount(card.source.amount),
    targetAccount: card.target.account.id,
    targetAmount: formatAmount(card.target.amount),
    description: card.description ?? '',
});

/** Создание передаёт ключ повтора, правка — версию. */
export function toRequest(state: TransferState, accounts: Accounts, { key = null, version = null }: { key?: string | null; version?: string | null } = {}): FormRequest {
    const amount = (raw: string): string => parseAmount(raw) ?? raw;

    return {
        occurred_at: state.occurredAt,
        source_account_id: state.sourceAccount,
        source_amount: amount(state.sourceAmount),
        target_account_id: state.targetAccount,
        target_amount: amount(targetAmountOf(state, accounts)),
        description: state.description.trim() === '' ? null : state.description,
        idempotency_key: key,
        version,
    };
}

/** Та же сумма в другой записи (`100` и `100,00`) — не изменение. */
export function isDirty(state: TransferState, initial: TransferState, accounts: Accounts): boolean {
    const comparable = (value: TransferState): string => JSON.stringify(toRequest({ ...value, sourceAmount: formatAmount(value.sourceAmount), targetAmount: formatAmount(value.targetAmount) }, accounts));

    return comparable(state) !== comparable(initial);
}

function amountError(raw: string): string | null {
    const amount = parseAmount(raw);
    if (raw.trim() === '') {
        return 'Введите сумму';
    }
    if (amount === null) {
        return 'Введите число, например 1 250,00';
    }
    if (/\.\d{3,}$/.test(amount)) {
        return 'Не больше двух знаков после запятой';
    }

    return /^[0.]*$/.test(amount) ? 'Сумма должна быть больше нуля' : null;
}

/** Подсказки до отправки; остальное проверяет сервер. */
export function validate(state: TransferState, accounts: Accounts): FieldErrors {
    const same = state.sourceAccount !== '' && state.sourceAccount === state.targetAccount;
    const errors: Record<FieldName, string | null> = {
        occurredAt: state.occurredAt === '' ? 'Укажите дату' : null,
        sourceAccount: state.sourceAccount === '' ? 'Выберите счёт' : null,
        sourceAmount: amountError(state.sourceAmount),
        targetAccount: state.targetAccount === '' ? 'Выберите счёт' : same ? 'Выберите другой счёт: переводить на тот же нельзя' : null,
        targetAmount: !state.sourceAccount || !state.targetAccount || sameCurrency(state, accounts) ? null : amountError(state.targetAmount),
        description: null,
    };

    return Object.fromEntries(Object.entries(errors).flatMap(([name, text]) => (text === null ? [] : [[name, text]])));
}

export interface SaveFailure {
    /** Ошибка перевода целиком; null — всё сказано у полей. */
    message: string | null;
    fields: FieldErrors;
    /** changed — изменили после открытия; saved — ключ занят другими данными. */
    conflict: 'changed' | 'saved' | null;
}

/** 409 бывает и не о переводе: в соседней вкладке сменили компанию. */
const CONFLICTS: Readonly<Record<string, SaveFailure['conflict']>> = { cash_transfer_changed: 'changed', cash_transfer_already_saved: 'saved' };

export const NO_FAILURE: SaveFailure = { message: null, fields: {}, conflict: null };

/** Сбой сети и 5xx не говорят, записан ли перевод: повтор с тем же ключом безопасен. */
export function saveFailure(error: unknown, creating: boolean): SaveFailure {
    if (error instanceof ApiError && error.status >= 400 && error.status < 500) {
        const fields = error.fields ?? {};

        return { message: Object.keys(fields).length > 0 ? null : error.message, fields, conflict: CONFLICTS[error.code] ?? null };
    }

    return {
        ...NO_FAILURE,
        message: creating
            ? 'Не удалось подтвердить сохранение. Повторите, не меняя данные: второй раз перевод не запишется.'
            : 'Не удалось подтвердить сохранение. Проверьте связь и повторите.',
    };
}

/** Исправленное поле больше не ошибка. «Выберите другой счёт» снимает смена любого из двух; сумму поступления в одной валюте не вводят — её ошибку не исправить. */
export function withoutErrors(failure: SaveFailure, patch: Partial<TransferState>, mirrored = false): SaveFailure {
    const fixed = [...Object.keys(patch), ...('sourceAccount' in patch ? ['targetAccount'] : []), ...(mirrored ? ['targetAmount'] : [])];
    const fields = Object.fromEntries(Object.entries(failure.fields).filter(([name]) => !fixed.includes(name)));

    return Object.keys(fields).length === Object.keys(failure.fields).length ? failure : { ...failure, fields };
}

/** Поля в порядке формы; ошибка без своего поля идёт последней. */
export function fieldLines(fields: FieldErrors): { name: FieldName | null; text: string }[] {
    const names = Object.keys(FIELD_LABELS) as FieldName[];

    return [
        ...names.flatMap((name) => (fields[name] === undefined ? [] : [{ name, text: `${FIELD_LABELS[name]}: ${fields[name]}` }])),
        ...Object.entries(fields).flatMap(([name, text]) => (name in FIELD_LABELS || text === undefined ? [] : [{ name: null, text }])),
    ];
}

/** Курс без хвостовых нулей: `0.010526315789473684` → `0,010526315789473684`. */
export const rateText = (rate: NonNullable<Card['rate']>): string => `1 ${rate.base} = ${rate.value.replace(/\.?0+$/, '').replace('.', ',')} ${rate.quote}`;

export function swapSides(state: TransferState, accounts: Accounts): Partial<TransferState> {
    return {
        sourceAccount: state.targetAccount, targetAccount: state.sourceAccount,
        sourceAmount: targetAmountOf(state, accounts), targetAmount: state.sourceAmount,
    };
}

function minor(raw: string): bigint {
    const [whole, fraction = ''] = raw.replace(/\s/g, '').replace(',', '.').split('.');
    return BigInt(whole + fraction.padEnd(2, '0'));
}

export function balanceHint(state: TransferState, options: FormOptions, original: Card | null = null): string {
    const account = options.accounts.find(a => a.id === state.sourceAccount);
    if (!account) return '';
    const now = money(account.balance, account.currency);
    if (state.occurredAt < options.default_date) return 'Сейчас на счёте ' + now;
    const prefix = 'На счёте ' + now;
    if (amountError(state.sourceAmount)) return prefix;
    let rest = minor(account.balance) - minor(state.sourceAmount);
    // В остатке на сегодня уже учтены проведённые плечи редактируемого перевода.
    if (original && !original.deleted_at && original.occurred_at <= options.default_date) {
        if (original.source.account.id === account.id) rest += minor(original.source.amount);
        if (original.target.account.id === account.id) rest -= minor(original.target.amount);
    }
    const digits = (rest < 0n ? -rest : rest).toString().padStart(3, '0');
    return prefix + (rest < 0n ? ', не хватает ' : ', останется ') +
        money(digits.slice(0, -2) + '.' + digits.slice(-2), account.currency);
}

export function enteredRate(state: TransferState, accounts: Accounts): string {
    const source = currencyOf(accounts, state.sourceAccount);
    const target = currencyOf(accounts, state.targetAccount);
    if (!source || !target || source === target || amountError(state.sourceAmount) || amountError(state.targetAmount)) return '';
    const divisor = minor(state.targetAmount);
    const digits = ((minor(state.sourceAmount) * 100000000n + divisor / 2n) / divisor).toString().padStart(9, '0');
    return rateText({ base: target, quote: source, value: digits.slice(0, -8) + '.' + digits.slice(-8) });
}

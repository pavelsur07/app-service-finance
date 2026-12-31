import { fieldFailure } from '@/react/shared/lib/fieldFailure';
import type { FieldFailure } from '@/react/shared/lib/fieldFailure';
import type { CounterpartyRequest, CounterpartyRow } from './counterparties.types';

export interface FormState {
    name: string;
    inn: string;
    kpp: string;
    type: string;
}

const FIELDS = ['name', 'inn', 'kpp', 'type'] as const;
export type FieldName = typeof FIELDS[number];
export type Failure = FieldFailure<FieldName>;
export const NO_FAILURE: Failure = { message: null, fields: {} };

/** Края — как на сервере: вместе с неразрывными пробелами и невидимыми символами из писем и Excel. */
const trim = (value: string): string => value.replace(/^[\p{Z}\p{Cc}\p{Cf}]+|[\p{Z}\p{Cc}\p{Cf}]+$/gu, '');

export const initialState = (card: CounterpartyRow | null): FormState => ({
    name: card?.name ?? '',
    inn: card?.inn ?? '',
    kpp: card?.kpp ?? '',
    type: card?.type ?? 'LEGAL_ENTITY',
});

export const isDirty = (state: FormState, initial: FormState): boolean => FIELDS.some((name) => state[name] !== initial[name]);

/** Проверка до отправки — те же правила, что на сервере; занятый ИНН знает только он. */
export function validate(state: FormState): Failure['fields'] {
    const fields: Failure['fields'] = {};
    const [name, inn, kpp] = [trim(state.name), trim(state.inn), trim(state.kpp)];
    if (name === '') fields.name = 'Введите наименование.';
    if (inn !== '' && !/^(\d{10}|\d{12})$/.test(inn)) fields.inn = 'ИНН — 10 или 12 цифр.';
    if (kpp !== '' && !/^\d{9}$/.test(kpp)) fields.kpp = 'КПП — 9 цифр.';
    else if (kpp !== '' && inn === '') fields.kpp = 'КПП указывается только вместе с ИНН.';

    return fields;
}

/** `id` — ключ повтора новой записи; у правки — null. */
export function toRequest(state: FormState, id: string | null): CounterpartyRequest {
    return { id, name: trim(state.name), inn: trim(state.inn) || null, kpp: trim(state.kpp) || null, type: state.type as CounterpartyRequest['type'] };
}

export const saveFailure = (error: unknown): Failure => fieldFailure(error, FIELDS, 'Не удалось сохранить контрагента. Попробуйте ещё раз.');

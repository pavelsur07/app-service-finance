import { describe, expect, it } from 'vitest';
import { ApiError } from '@/api/client';
import type { Card } from './transfer.api';
import { swapSides, balanceHint, enteredRate, cardState, fieldLines, isDirty, NO_FAILURE, newState, rateText, sameCurrency, saveFailure, toRequest, validate, withoutErrors } from './transferForm';
import type { TransferState } from './transferForm';

const accounts = [{ id: 'rub', name: 'Касса', currency: 'RUB' }, { id: 'rub2', name: 'Банк', currency: 'RUB' }, { id: 'usd', name: 'Доллары', currency: 'USD' }].map(account => ({ ...account, balance: '9501.25' }));
const state: TransferState = { occurredAt: '2026-08-09', sourceAccount: 'rub', sourceAmount: '9 500,25', targetAccount: 'usd', targetAmount: '100', description: '' };
const leg = (id: string, amount: string, currency: string) => ({ transaction_id: `tx-${id}`, account: { id, name: id }, amount, currency, category: [] });
const card: Card = {
    id: 't', version: 'v1', occurred_at: '2026-08-09', source: leg('rub', '9500.25', 'RUB'), target: leg('usd', '100.00', 'USD'),
    rate: { base: 'RUB', quote: 'USD', value: '0.010500000000000000' }, description: null, deleted_at: null, edit_blocked_reason: null, actions: { edit: true, delete: true, restore: false },
};

describe('transferForm', () => {
    it('sends plain decimals with the key or the version', () => {
        expect(toRequest(state, accounts, { key: 'k' })).toEqual({
            occurred_at: '2026-08-09', source_account_id: 'rub', source_amount: '9500.25', target_account_id: 'usd', target_amount: '100', description: null, idempotency_key: 'k', version: null,
        });
        expect(toRequest(state, accounts, { version: 'v1' })).toMatchObject({ idempotency_key: null, version: 'v1' });
    });

    it('repeats the source amount for accounts in one currency only', () => {
        const same = { ...state, targetAccount: 'rub2', targetAmount: '7' };
        expect(sameCurrency(same, accounts)).toBe(true);
        expect(toRequest(same, accounts, {}).target_amount).toBe('9500.25');
        expect(validate({ ...same, targetAmount: '' }, accounts)).toEqual({});
        expect(sameCurrency({ ...state, sourceAccount: '', targetAccount: '' }, accounts)).toBe(false);
    });

    it('ignores another notation of the same amount', () => {
        const initial = cardState(card);
        expect(initial.sourceAmount).toBe('9500,25');
        expect(isDirty({ ...initial, sourceAmount: '9 500.25', targetAmount: '100' }, initial, accounts)).toBe(false);
        expect(isDirty({ ...initial, targetAmount: '101' }, initial, accounts)).toBe(true);
    });

    it('explains empty and wrong fields', () => {
        expect(Object.keys(validate(newState({ default_date: '', accounts }), accounts))).toEqual(['occurredAt', 'sourceAccount', 'sourceAmount', 'targetAccount']);
        expect(validate({ ...state, targetAccount: 'rub', sourceAmount: '0' }, accounts)).toEqual({
            sourceAmount: 'Сумма должна быть больше нуля', targetAccount: 'Выберите другой счёт: переводить на тот же нельзя',
        });
        expect(validate({ ...state, sourceAmount: 'сто', targetAmount: '1,234' }, accounts)).toEqual({
            sourceAmount: 'Введите число, например 1 250,00', targetAmount: 'Не больше двух знаков после запятой',
        });
    });

    it('tells a refusal from a lost answer', () => {
        expect(saveFailure(new ApiError(409, 'cash_transfer_already_saved', 'x'), true).conflict).toBe('saved');
        expect(saveFailure(new ApiError(409, 'cash_transfer_changed', 'x'), false).conflict).toBe('changed');
        // Компанию сменили в соседней вкладке: перечитывать перевод нельзя.
        expect(saveFailure(new ApiError(409, 'company_changed', 'x'), false)).toEqual({ message: 'x', fields: {}, conflict: null });
        expect(saveFailure(new ApiError(500, 'code', 'x'), true).message).toContain('второй раз перевод не запишется');
        expect(saveFailure(new ApiError(0, 'code', 'x'), false).message).toContain('Проверьте связь');
    });

    it('drops the error of a corrected field and keeps the form order', () => {
        const failure = { ...NO_FAILURE, fields: { targetAmount: 'Б', occurredAt: 'А', other: 'В' } };
        expect(fieldLines(failure.fields)).toEqual([{ name: 'occurredAt', text: 'Дата перевода: А' }, { name: 'targetAmount', text: 'Сумма поступления: Б' }, { name: null, text: 'В' }]);
        expect(withoutErrors(failure, { occurredAt: '2026-01-01' }).fields).toEqual({ targetAmount: 'Б', other: 'В' });
        expect(withoutErrors(failure, { description: '' })).toBe(failure);
        expect(withoutErrors({ ...NO_FAILURE, fields: { targetAccount: 'тот же' } }, { sourceAccount: 'rub2' }).fields).toEqual({});
        // Счета стали в одной валюте: сумма поступления больше не вводится.
        expect(withoutErrors(failure, { targetAccount: 'rub2' }, true).fields).toEqual({ occurredAt: 'А', other: 'В' });
    });

    it('shows the rate without padding zeros', () => {
        expect(rateText({ base: 'RUB', quote: 'USD', value: '0.010500000000000000' })).toBe('1 RUB = 0,0105 USD');
        expect(rateText({ base: 'USD', quote: 'RUB', value: '100.000000000000000000' })).toBe('1 USD = 100 RUB');
    });
});

it('shows present balances, swaps both amounts and derives a live rate', () => {
    const options = { default_date: state.occurredAt, accounts };
    expect(balanceHint(state, options)).toContain('останется 1,00');
    expect(balanceHint({ ...state, sourceAmount: '9502' }, options)).toContain('не хватает 0,75');
    expect(balanceHint({ ...state, occurredAt: '2025-01-01' }, options)).toMatch(/^Сейчас на счёте [^,]+,25[^,]*$/);
    expect(swapSides(state, accounts)).toMatchObject({ sourceAccount: 'usd', sourceAmount: '100', targetAccount: 'rub', targetAmount: '9 500,25' });
    expect(enteredRate(state, accounts)).toBe('1 USD = 95,0025 RUB');
    expect(swapSides({ ...state, targetAccount: 'rub2' }, accounts).sourceAmount).toBe(state.sourceAmount);
});

it('undoes the posted legs only in the edit balance forecast', () => {
    const options = { default_date: card.occurred_at, accounts };
    expect(balanceHint(state, options, card).replace(/\s/g,'')).toContain('останется9501,25');
    const swapped = { ...state, ...swapSides(state, accounts) };
    expect(balanceHint(swapped, options, card).replace(/\s/g,'')).toContain('останется9301,25');
    expect(balanceHint(state, options, { ...card, occurred_at: '2027-01-01' })).toContain('останется 1,00');
});

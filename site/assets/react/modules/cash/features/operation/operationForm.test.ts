import { describe, expect, it } from 'vitest';
import { ApiError } from '@/api/client';
import type { Card } from './operation.api';
import { cardState, formatAmount, isDirty, newState, parseAmount, saveFailure, summaryLines, toRequest, validate } from './operationForm';

const options = { default_date: '2026-12-29', accounts: [{ id: 'a1', name: 'Счёт', currency: 'RUB', is_default: true }], categories: [], projects: [], responsibility_centers: [] };
const state = { ...newState(options), amount: '1250,50' };

describe('сумма', () => {
    it.each([['1 250,5', '1250.5', '1250,50'], ['1\xa0250', '1250', '1250,00'], ['007', '007', '7,00'], ['0,1', '0.1', '0,10'], ['1,005', '1.005', '1,005']])('%s', (raw, parsed, shown) => {
        expect(parseAmount(raw)).toBe(parsed);
        expect(formatAmount(raw)).toBe(shown);
    });

    it.each(['', '-5', '1,2,3', 'сто'])('не число: «%s»', (raw) => {
        expect(parseAmount(raw)).toBeNull();
        expect(formatAmount(raw)).toBe(raw);
    });
});

describe('форма', () => {
    it('новая операция — основной счёт, приток, дата сервера', () => {
        expect(newState(options)).toMatchObject({ money_account_id: 'a1', direction: 'INFLOW', occurred_at: '2026-12-29' });
    });

    it('пустые поля уходят как null, сумма — с точкой', () => {
        expect(toRequest(state, 'k')).toEqual({
            idempotency_key: 'k', occurred_at: '2026-12-29', money_account_id: 'a1', direction: 'INFLOW', amount: '1250.50',
            cashflow_category_id: null, project_direction_id: null, responsibility_center_id: null, counterparty_id: null, description: null,
        });
    });

    it('другая запись той же суммы — не изменение', () => {
        expect(isDirty({ ...state, amount: '1 250,5' }, state)).toBe(false);
        expect(isDirty({ ...state, amount: '1250,51' }, state)).toBe(true);
        expect(isDirty({ ...state, description: 'Аренда' }, state)).toBe(true);
    });

    it.each([['', 'Укажите сумму'], ['сто', 'Введите число, например 1 250,00'], ['0,00', 'Сумма должна быть больше нуля']])('сумма «%s»', (amount, text) => {
        expect(validate({ ...state, amount })).toEqual({ amount: text });
    });

    it('обязательные поля', () => {
        expect(validate(state)).toEqual({});
        expect(Object.keys(validate({ ...state, occurred_at: '', money_account_id: '' }))).toEqual(['occurredAt', 'moneyAccount']);
    });
});

describe('ошибка сохранения', () => {
    it('ошибки полей — без общего текста, в порядке формы', () => {
        const failure = saveFailure(new ApiError(422, 'validation_failed', 'Проверьте поля формы.', { cashflowCategory: 'Нет статьи', amount: 'Мало', extra: 'Прочее' }), true);
        expect(summaryLines(failure)).toEqual(['Сумма: Мало', 'Статья ДДС: Нет статьи', 'Прочее']);
    });

    it('отказ правила — текст сервера; 409 — операция уже записана', () => {
        expect(saveFailure(new ApiError(422, 'domain_rule_violated', 'Период закрыт'), false)).toEqual({ message: 'Период закрыт', fields: {}, recorded: false });
        expect(saveFailure(new ApiError(409, 'cash_transaction_already_saved', 'Уже записана'), true).recorded).toBe(true);
    });

    it.each([new ApiError(0, 'network_error', 'x'), new ApiError(502, 'x', 'Bad gateway'), new TypeError('x')])('неизвестный исход', (error) => {
        expect(saveFailure(error, true).message).toContain('Повторите, не меняя данные');
        expect(saveFailure(error, false).message).not.toContain('не меняя данные');
    });
});

it('не выбирает первый счёт без единственного основного', () => {
    const other = {id:'a2', name:'Касса', currency:'RUB', is_default:false};
    expect(newState({...options,accounts:[other]}).money_account_id).toBe('');
    expect(newState({...options,accounts:[other,...options.accounts]}).money_account_id).toBe('a1');
    expect(newState({...options,accounts:[{...other,is_default:true},...options.accounts]}).money_account_id).toBe('');
});

it('правка без выбора сохраняет все ссылки вне текущей выдачи', () => {
    const card = {
        occurred_at: '2026-01-01', direction: 'OUTFLOW', amount: '100.00', account: { id: 'closed' },
        category: { id: 'disabled' }, project: { id: 'parent' }, responsibility_center: { id: 'archived' },
        counterparty: { id: 'old-party' },
    } as unknown as Card;
    expect(toRequest(cardState(card), null)).toMatchObject({
        money_account_id: 'closed', cashflow_category_id: 'disabled', project_direction_id: 'parent',
        responsibility_center_id: 'archived', counterparty_id: 'old-party',
    });
});

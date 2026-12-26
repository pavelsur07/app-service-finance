import { describe, expect, it } from 'vitest';
import { ApiError } from '@/api/client';
import { pricingFields, abilities, adjustmentAmount, adjustmentErrors, formatQty, fromDecimal, mayHaveChanged, readTab, reducesAmount, toDecimal, toSearch } from './card';

const NBSP = String.fromCharCode(160);

describe('вкладка в адресе', () => {
    it('читает значения прежней страницы, незнакомое — позиции', () => {
        expect(['?tab=charges', '?tab=adjustments', '?tab=items', '?tab=x', ''].map(readTab)).toEqual(['charges', 'adjustments', 'items', 'items', 'items']);
        expect([toSearch('items'), toSearch('charges')]).toEqual(['', '?tab=charges']);
    });
});

describe('доступные действия', () => {
    it('черновик правится целиком, у подтверждённой — только корректировки и отмена', () => {
        expect(abilities('draft', true)).toEqual({ edit: true, open: true });
        expect(abilities('confirmed', true)).toEqual({ edit: false, open: true });
    });

    it('отменённой и читателю — ничего', () => {
        const none = { edit: false, open: false };
        expect([abilities('cancelled', true), abilities('draft', false)]).toEqual([none, none]);
    });
});

describe('числа', () => {
    it('ввод человека превращает в строку для сервера', () => {
        expect(['1 234,5', `1${NBSP}000`, '10.25', 'abc'].map(toDecimal)).toEqual(['1234.5', '1000', '10.25', 'abc']);
    });

    it('значение сервера показывает в поле без лишних нулей', () => {
        expect(['1500.00', '0.50', '0.05', '100', '10.25'].map(fromDecimal)).toEqual(['1500', '0,5', '0,05', '100', '10,25']);
    });

    it('количество — без нулевых копеек', () => {
        expect(['2.00', '100.00', '0.50', '0.05', '1000.25'].map(formatQty)).toEqual(['2', '100', '0,5', '0,05', `1${NBSP}000,25`]);
    });
});

it('знак суммы выбирает только исправление', () => {
    expect([adjustmentAmount('correction', 'decrease', '1 000,5'), adjustmentAmount('correction', 'increase', '7'), adjustmentAmount('return', 'decrease', '7')]).toEqual(['-1000.5', '7', '7']);
    expect(adjustmentAmount('correction', 'decrease', ' ')).toBe('');
});

it('исправление без направления или с минусом в сумме не отправляется', () => {
    expect(Object.keys(adjustmentErrors('correction', '', '7'))).toEqual(['direction']);
    expect(['-7', ' −7'].map((input) => Object.keys(adjustmentErrors('correction', 'decrease', input)))).toEqual([['amount'], ['amount']]);
    expect([adjustmentErrors('correction', 'increase', '7'), adjustmentErrors('return', '', '-7')]).toEqual([{}, {}]);
});

it('сумму уменьшают возврат и скидка', () => {
    expect((['return', 'discount', 'correction'] as const).map(reducesAmount)).toEqual([true, true, false]);
});

it('карточка перечитывается после любого отказа, кроме ошибок полей', () => {
    expect([new ApiError(0, 'network_error', ''), new ApiError(500, 'http_error', ''), new ApiError(409, 'invalid_state', ''), new Error('x')].map((error) => mayHaveChanged(error))).toEqual([true, true, true, true]);
    const invalid = new ApiError(422, 'validation_failed', '', { amount: 'Укажите сумму.' });
    expect(mayHaveChanged(invalid)).toBe(false);
    // Ответ потерян, затем та же форма отклонена из-за поля: первая отправка могла пройти.
    expect(mayHaveChanged(invalid, true)).toBe(true);
});

it('отличает нулевую ставку от освобождения и сохраняет нулевые затраты', () => {
    expect(pricingFields('included', '0', '0')).toEqual({ vatMode: 'included', vatRate: 0, plannedCost: '0' });
    expect(pricingFields('exempt', '22', '10,25')).toEqual({ vatMode: 'exempt', vatRate: null, plannedCost: '10.25' });
    expect(pricingFields('', '', '')).toEqual({ vatMode: null, vatRate: null, plannedCost: null });
    expect(pricingFields('extra', '', '').vatRate).toBeNull();
});

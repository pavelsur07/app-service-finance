import { describe, expect, it } from 'vitest';
import { abilities, formatQty, fromDecimal, readTab, reducesAmount, toDecimal, today, toSearch } from './card';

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

    it('отменённой, закрытой и читателю — ничего', () => {
        const none = { edit: false, open: false };
        expect([abilities('cancelled', true), abilities('closed', true), abilities('draft', false)]).toEqual([none, none, none]);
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

it('сумму уменьшают возврат и скидка', () => {
    expect((['return', 'discount', 'correction'] as const).map(reducesAmount)).toEqual([true, true, false]);
});

it('сегодня — по местному времени', () => {
    expect(today(new Date(2026, 0, 5, 23, 59))).toBe('2026-01-05');
});

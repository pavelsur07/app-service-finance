import { describe, expect, it } from 'vitest';
import { commonErrors, fillLast, fromKopecks, isChanged, kopecks, rowError, toRows, totalOf } from './splits';

const row = (key: number, amount: string) => ({ key, categoryId: `c${key}`, amount });

describe('разбивка', () => {
    it('складывает в копейках', () => {
        expect(totalOf([row(1, '0,1'), row(2, '0,2')])).toBe(30);
        expect(kopecks('1 250,5')).toBe(125050);
        expect(kopecks('сто')).toBe(0);
        expect([fromKopecks(5), fromKopecks(-125050)]).toEqual(['0.05', '-1250.50']);
    });

    it('остаток — в последнюю строку', () => {
        expect(fillLast([row(1, '600'), row(2, '')], 100000)).toEqual([row(1, '600'), row(2, '400,00')]);
        expect(fillLast([row(1, '5')], 100000)).toEqual([row(1, '1000,00')]);
        expect(fillLast([row(1, '1000'), row(2, '5')], 100000)).toBeNull();
    });

    it('изменения — по значениям, а не по записи суммы', () => {
        expect(isChanged([row(1, '5000,00')], [row(1, '5000')])).toBe(false);
        expect(isChanged([row(1, '5000,01')], [row(1, '5000')])).toBe(true);
        expect(isChanged([row(1, '5000')], [row(1, '5000'), row(2, '')])).toBe(true);
    });

    it('запрос и ошибки', () => {
        expect(toRows([row(1, '1 250,50')])).toEqual([{ cashflow_category_id: 'c1', amount: '1250.50' }]);
        const fields = { 'rows[1].amount': 'Мало', rows: 'Сумма не равна' };
        expect(rowError(fields, 1, 'amount')).toBe('Мало');
        expect(rowError(fields, 0, 'amount')).toBeUndefined();
        expect(commonErrors(fields)).toEqual(['Сумма не равна']);
    });
});

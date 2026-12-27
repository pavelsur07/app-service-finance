import { describe, expect, it } from 'vitest';
import { formatDecimal } from '@/react/shared/format/amount';
import { count, dayMonth, isFailed, money, percent, productTitle } from './format';

describe('числа плана и факта', () => {
    it('нет данных — прочерк, а не ноль', () => {
        expect([count(null), money(null, 0), percent(null)]).toEqual(['—', '—', '—']);
        expect([count(0), money('0.00', 0), percent('0.0')]).toEqual(['0', '0', '0,0']);
    });

    it('отрицательные и копейки — как во всём приложении', () => {
        expect([count(-1), money('-1000.50', 2)]).toEqual([formatDecimal('-1', 0), formatDecimal('-1000.50', 2)]);
    });
});

describe('провал выполнения', () => {
    const closed = { maturing: false, fact_incomplete: false };

    it('только ниже 90 % у закрытой строки с полным фактом', () => {
        expect(isFailed('89.9', closed)).toBe(true);
        expect(isFailed('90.0', closed)).toBe(false);
        expect(isFailed(null, closed)).toBe(false);
        expect(isFailed('10.0', { ...closed, maturing: true })).toBe(false);
        expect(isFailed('10.0', { ...closed, fact_incomplete: true })).toBe(false);
    });
});

describe('подписи', () => {
    it('артикул с размером, без артикула — SKU', () => {
        expect(productTitle({ sku: '1', supplier_sku: 'A-1', size: 'M' })).toBe('A-1 · M');
        expect(productTitle({ sku: '1', supplier_sku: null, size: '' })).toBe('1');
        expect(dayMonth('2026-12-07')).toBe('07.12');
    });
});

import { describe, expect, it } from 'vitest';
import { formFromRow, importItems, listSearch, matchedText, parseRub, readListState, validateForm } from './selfBuyouts';
import type { SelfBuyout, SelfBuyoutListing, SelfBuyoutPreviewRow } from './self-buyouts.types';

const listing: SelfBuyoutListing = { id: 'l1', sku: '123', supplier_sku: 'ART-1', title: 'Платье', channel: 'ozon', size: null };

describe('адрес списка', () => {
    it('по умолчанию пусто, кривые даты и страница отбрасываются', () => {
        expect(readListState('?from=2026-11-01&to=bad&page=0')).toEqual({ from: '2026-11-01', to: '', page: 1 });
        expect(listSearch({ from: '', to: '', page: 1 })).toBe('');
        expect(listSearch(readListState('?from=2026-11-01&to=2026-11-30&page=2'))).toBe('?from=2026-11-01&to=2026-11-30&page=2');
    });
});

describe('parseRub', () => {
    it('пробелы, запятая и копейки; пусто — ноль; лишнее — ошибка', () => {
        expect(['1 500,5', '1500', '', '0,05', '00012'].map(parseRub)).toEqual(['1500.50', '1500.00', '0.00', '0.05', '12.00']);
        expect(['abc', '1,234', '-5', '123456789'].map(parseRub)).toEqual([null, null, null, null]);
    });
});

describe('validateForm', () => {
    const values = { listing, date: '2026-11-10', quantity: '2', agentFee: '150,5', goodsReturned: false };

    it('исправная форма — пакетная строка API', () => {
        expect(validateForm(values, '2026-12-21')).toEqual({
            errors: {},
            item: { listing_id: 'l1', date: '2026-11-10', quantity: 2, agent_fee: '150.50', goods_returned: false },
        });
    });

    it('ошибки по полям: товар, будущая дата, штуки, сумма', () => {
        const { errors, item } = validateForm({ listing: null, date: '2026-12-22', quantity: '0', agentFee: 'x', goodsReturned: true }, '2026-12-21');
        expect(item).toBeNull();
        expect(Object.keys(errors).sort()).toEqual(['agentFee', 'date', 'listing', 'quantity']);
        expect(validateForm({ ...values, quantity: '1.5' }, '2026-12-21').errors.quantity).toBeDefined();
        expect(validateForm({ ...values, quantity: '100001' }, '2026-12-21').errors.quantity).toBeDefined();
    });

    it('правка: сумма с запятой, ноль — пустое поле', () => {
        const row: SelfBuyout = { id: 'x', date: '2026-11-10', listing_id: 'l1', listing, quantity: 3, matched_quantity: 3, agent_fee: '0.00', goods_returned: true, pending: false, day_counted: true };
        expect(formFromRow(row).agentFee).toBe('');
        expect(formFromRow({ ...row, agent_fee: '99.90' }).agentFee).toBe('99,90');
    });
});

describe('importItems', () => {
    it('только исправные строки с товаром', () => {
        const ok: SelfBuyoutPreviewRow = { row: 2, article: '123', date: '2026-11-10', listing, quantity: 1, agent_fee: '10.00', goods_returned: true, error: null };
        const bad: SelfBuyoutPreviewRow = { ...ok, row: 3, error: 'Товар не найден.', listing: null };
        expect(importItems([ok, bad])).toEqual([{ listing_id: 'l1', date: '2026-11-10', quantity: 1, agent_fee: '10.00', goods_returned: true }]);
    });
});

describe('matchedText', () => {
    it('учтено, частично, нет продаж, пересчёт', () => {
        expect(matchedText({ quantity: 2, matched_quantity: 2, pending: false, day_counted: true })).toEqual({ text: 'Учтено', warn: false });
        expect(matchedText({ quantity: 3, matched_quantity: 1, pending: false, day_counted: true })).toEqual({ text: 'Учтено 1 из 3: продаж меньше', warn: true });
        expect(matchedText({ quantity: 3, matched_quantity: 0, pending: false, day_counted: true }).warn).toBe(true);
        expect(matchedText({ quantity: 3, matched_quantity: 0, pending: true, day_counted: true }).text).toBe('Пересчитывается');
        expect(matchedText({ quantity: 3, matched_quantity: 0, pending: false, day_counted: false })).toEqual({ text: 'День ещё не посчитан', warn: false });
    });
});

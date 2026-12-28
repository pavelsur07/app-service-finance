import { describe, expect, it } from 'vitest';
import { formFromHint, formFromRow, historyAction, historyChanges, importItems, listSearch, matchedText, parseRub, priceHint, readListState, validateForm } from './selfBuyouts';
import type { SelfBuyout, SelfBuyoutHistory, SelfBuyoutListing, SelfBuyoutPreviewRow } from './self-buyouts.types';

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
    const values = { id: null, listing, date: '2026-11-10', quantity: '2', agentFee: '150,5', salePrice: '', purpose: 'promotion' as const };

    it('исправная форма — пакетная строка API', () => {
        expect(validateForm(values, '2026-12-21')).toEqual({
            errors: {},
            item: { listing_id: 'l1', date: '2026-11-10', quantity: 2, agent_fee: '150.50', sale_price: null, purpose: 'promotion' },
        });
    });

    it('цена продажи и правка по id; ноль и мусор — ошибка', () => {
        expect(validateForm({ ...values, id: 'm1', salePrice: '1 390,5' }, '2026-12-21').item).toMatchObject({ id: 'm1', sale_price: '1390.50' });
        expect(['0', '0,00', 'x'].map((salePrice) => Object.keys(validateForm({ ...values, salePrice }, '2026-12-21').errors))).toEqual([['salePrice'], ['salePrice'], ['salePrice']]);
    });

    it('ошибки по полям: товар, будущая дата, штуки, сумма', () => {
        const { errors, item } = validateForm({ ...values, listing: null, date: '2026-12-22', quantity: '0', agentFee: 'x' }, '2026-12-21');
        expect(item).toBeNull();
        expect(Object.keys(errors).sort()).toEqual(['agentFee', 'date', 'listing', 'quantity']);
        expect(validateForm({ ...values, quantity: '1.5' }, '2026-12-21').errors.quantity).toBeDefined();
        expect(validateForm({ ...values, quantity: '100001' }, '2026-12-21').errors.quantity).toBeDefined();
    });

    it('подсказка: в форме всё, что нужно для записи отметки с ценой', () => {
        const values = formFromHint({ date: '2026-11-10', listing, price: '390.50', usual_price: '5000.00', quantity: 2 });
        expect(values).toMatchObject({ id: null, salePrice: '390,50' });
        expect(validateForm(values, '2026-11-25')).toMatchObject({ item: { listing_id: 'l1', date: '2026-11-10', quantity: 2, sale_price: '390.50' } });
    });

    it('правка: сумма с запятой, ноль — пустое поле', () => {
        const row: SelfBuyout = { id: 'x', date: '2026-11-10', listing_id: 'l1', listing, quantity: 3, matched_quantity: 3, agent_fee: '0.00', goods_returned: true, pending: false, day_counted: true, sale_price: null, sold_quantity: 3, averaged: false, revenue: null, cost_price_unit: null, cost_price_return: null, cost_price_missing: false, purpose: 'goods_return' };
        expect(formFromRow(row)).toMatchObject({ id: 'x', agentFee: '', salePrice: '', purpose: 'goods_return' });
        expect(['390.00', '390.50'].map((sale_price) => formFromRow({ ...row, sale_price }).salePrice)).toEqual(['390', '390,50']);
        expect(formFromRow({ ...row, agent_fee: '99.90' }).agentFee).toBe('99,90');
    });
});

describe('importItems', () => {
    it('только исправные строки с товаром', () => {
        const ok: SelfBuyoutPreviewRow = { row: 2, article: '123', date: '2026-11-10', listing, quantity: 1, agent_fee: '10.00', sale_price: '390.00', purpose: 'goods_return', error: null };
        const bad: SelfBuyoutPreviewRow = { ...ok, row: 3, error: 'Товар не найден.', listing: null };
        expect(importItems([ok, bad])).toEqual([{ listing_id: 'l1', date: '2026-11-10', quantity: 1, agent_fee: '10.00', sale_price: '390.00', purpose: 'goods_return' }]);
        expect(importItems([{ ...ok, purpose: null }])[0].purpose).toBeNull();
    });
});

describe('priceHint', () => {
    const cheap = { price: '390.00', buyer_price: '250.00', quantity: 1 };
    const dear = { price: '5000.00', buyer_price: '2419.05', quantity: 1 };

    it('предупреждает о средней при разных ценах и о цене, которой не было', () => {
        expect(priceHint([cheap, dear], '')).toEqual({ text: expect.stringContaining('разным ценам'), warn: true });
        expect(priceHint([cheap, dear], '391')).toEqual({ text: expect.stringContaining('не будет учтён'), warn: true });
        expect([priceHint([cheap, dear], '5 000'), priceHint([cheap], ''), priceHint(null, ''), priceHint([], '391')].map((hint) => hint.warn)).toEqual([false, false, false, false]);
    });
});

describe('matchedText', () => {
    const plain = { sale_price: null, sold_quantity: 3, averaged: false };
    const priced = { quantity: 1, pending: false, day_counted: true, sold_quantity: 2 };

    it('цена усреднена и продажа по цене не найдена', () => {
        expect(matchedText({ ...priced, matched_quantity: 1, sale_price: null, averaged: true })).toEqual({ text: 'Учтено, цена усреднена: уточните', warn: true });
        expect(matchedText({ ...priced, matched_quantity: 0, sale_price: '391.00', averaged: false }).text).toBe('Продажа по этой цене не найдена или учтена другой отметкой');
        expect(matchedText({ ...priced, matched_quantity: 0, sale_price: null, averaged: false }).text).toBe('Продажи дня учтены другой отметкой');
        expect(matchedText({ ...priced, matched_quantity: 0, sold_quantity: 0, sale_price: '391.00', averaged: false }).text).toBe('Нет продаж в этот день');
    });

    it('учтено, частично, нет продаж, пересчёт', () => {
        expect(matchedText({ ...plain, quantity: 2, matched_quantity: 2, pending: false, day_counted: true })).toEqual({ text: 'Учтено', warn: false });
        expect(matchedText({ ...plain, quantity: 3, matched_quantity: 1, pending: false, day_counted: true })).toEqual({ text: 'Учтено 1 из 3: продаж меньше', warn: true });
        expect(matchedText({ ...plain, quantity: 3, matched_quantity: 0, pending: false, day_counted: true }).warn).toBe(true);
        expect(matchedText({ ...plain, quantity: 3, matched_quantity: 0, pending: true, day_counted: true }).text).toBe('Пересчитывается');
        expect(matchedText({ ...plain, quantity: 3, matched_quantity: 0, pending: false, day_counted: false })).toEqual({ text: 'День ещё не посчитан', warn: false });
    });
});

describe('журнал изменений', () => {
    const entry = (patch: Partial<SelfBuyoutHistory>): SelfBuyoutHistory => ({
        id: 'h1', at: '2026-12-21T18:05:00+03:00', action: 'update', actor: 'owner@example.test', listing_id: 'l1', listing, date: '2026-11-10',
        quantity: null, agent_fee: null, goods_returned: null, sale_price: null, purpose: null, ...patch,
    });

    it('изменение — только изменившиеся поля «было → стало»', () => {
        const text = historyChanges(entry({ quantity: { before: 2, after: 3 }, goods_returned: { before: true, after: false } }));
        expect(text).toBe('Штук: 2 шт. → 3 шт.; Товар вернулся: да → нет');
        expect(historyAction(entry({}))).toBe('Изменена');
        expect(historyChanges(entry({ sale_price: { before: null, after: '390.00' } }))).toBe('Цена продажи: — → 390,00 ₽');
        expect(historyChanges(entry({ purpose: { before: 'promotion', after: 'goods_return' } }))).toBe('Цель: Продвижение → Возврат товара');
    });

    it('добавление — новые значения, удаление — прежние', () => {
        const created = entry({ action: 'create', quantity: { before: null, after: 1 }, agent_fee: { before: null, after: '1500.50' }, goods_returned: { before: null, after: true } });
        expect(historyChanges(created)).toMatch(/^Штук: 1 шт\.; Вознаграждение: 1\s500,50 ₽$/u);
        const deleted = entry({ action: 'delete', quantity: { before: 4, after: null }, agent_fee: { before: '0.00', after: null }, goods_returned: { before: false, after: null } });
        expect(historyChanges(deleted)).toMatch(/^Штук: 4 шт\.; Вознаграждение: 0,00 ₽; Товар вернулся: нет$/u);
        expect(historyAction(deleted)).toBe('Удалена');
    });
});

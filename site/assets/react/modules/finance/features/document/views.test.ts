import { createElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';
import type { Card } from './document.api';
import { Reconciliation } from './Basis';
import { DocumentCard } from './ShowPage';

const operation = { id: 'o1', category: { id: 'c', name: 'Хостинг' }, nature: 'EXPENSE', refund: true, amount: '100.00', amountRub: '-8251.43', counterparty: null, project: null, responsibilityCenter: null, comment: null };
const basis = { id: 'tx', date: '2026-11-15', account: 'Валютный', direction: 'INFLOW', amount: '1000.00', allocated: '100.00', remaining: '900.00', available: '1000.00' };
const card = {
    id: 'd1', version: 'v', date: '2026-11-20', number: 'A-1', type: 'OTHER', typeLabel: '9. Прочие', status: 'ACTIVE', statusLabel: 'Активен', unmapped: false, nature: 'EXPENSE', refund: true,
    description: null, counterparty: null, project: null, responsibilityCenter: null, currency: 'USD', fx: { rate: '82.51430000', rateDate: '2026-11-14', basisRub: '82514.30' }, basis,
    operations: [operation, { ...operation, id: 'o2', category: null, nature: null, refund: false, amount: '7.00', amountRub: null }],
    actions: { edit: true, copy: false, delete: true }, links: { settlementSource: null, settlementCard: null, payroll: null },
} as unknown as Card;
const show = (value: Card): string => renderToStaticMarkup(createElement(DocumentCard, { card: value })).replace(/\xa0/g, ' ');

describe('просмотр документа', () => {
    it('валютный возврат: курс, рубли, пометка', () => {
        const html = show(card);
        expect(html).toContain('82,5143 ₽ за 1 USD');
        expect(html).toContain('установлен 14.11.2026');
        expect(html).toContain('возврат, вычитается');
        expect(html).toContain('В ОПиУ, ₽');
        expect(html).toContain('−8 251,43');
        expect(html).toContain('Нужно указать статью');
        expect(html).toContain('href="/documents/d1/edit"');
    });

    it('рублёвый без права правки: рубль в заголовке, колонки ОПиУ и кнопки нет', () => {
        const html = show({ ...card, currency: 'RUB', fx: null, actions: { edit: false, copy: false, delete: false } });
        expect(html).toContain('Сумма, ₽');
        expect(html).not.toContain('В ОПиУ, ₽');
        expect(html).not.toContain('/edit');
    });

    it('нет курса — предупреждение, а не сумма', () => {
        expect(show({ ...card, fx: { rate: null, rateDate: null, basisRub: null } })).toContain('Нет курса USD');
    });
});

describe('сверка с основанием', () => {
    const render = (rest: number): string => renderToStaticMarkup(createElement(Reconciliation, { basis: basis as NonNullable<Card['basis']>, currency: 'RUB', rest, dirty: false, onFill: () => undefined }));

    it.each([[-1, 'Сохранить нельзя', false], [0, 'Всё распределено', false], [50, 'другими документами', true]])('остаток %i', (rest, text, fill) => {
        expect(render(rest)).toContain(text);
        expect(render(rest).includes('Добавить операцию на остаток')).toBe(fill);
    });
});

import { createElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';
import type { JournalRow } from './journal.types';
import { JournalTable, kindText } from './JournalTable';

const line = (name: string): JournalRow['accounts'][number] => ({ name, direction: 'increase' });
const row: JournalRow = {
    id: 'd', number: '45', version: 1, kind: 'operation', status: 'posted', date: '2026-12-01', reason: 'Поставка', author: 'Анна', original: null, reversal: null, reversed: false,
    fromCash: false, cashSource: null, fromAccrual: false, accrualSource: null, accounts: [line('Товары'), { name: 'Деньги', direction: 'decrease' }], lines: 2, amount: '123456', uneven: false,
};
const render = (over: Partial<JournalRow>): string => renderToStaticMarkup(createElement(JournalTable, {
    items: [{ ...row, ...over }], currency: 'RUB', digits: 2, permissions: { prepare: true, post: true }, onDelete: () => undefined,
})).replaceAll('\u00a0', ' ').replaceAll('\u202f', ' ');

describe('JournalTable', () => {
    it('сумма до копейки, направление названо словом', () => {
        const html = render({});
        expect(html).toContain('1 234,56');
        expect(html).toContain('aria-label="уменьшение"');
    });

    it('до трёх строк; больше — две и «и ещё N»', () => {
        const accounts = ['А', 'Б', 'В'].map(line);
        expect(render({ accounts, lines: 3 }).match(/vf-bj-acc"/g)).toHaveLength(3);
        const html = render({ accounts, lines: 5 });
        expect(html.match(/vf-bj-acc"/g)).toHaveLength(2);
        expect(html).toContain('и ещё 3');
    });

    it('неравный черновик предупреждает, пустой — нет', () => {
        expect(render({ status: 'draft', amount: null, uneven: true })).toContain('не сходится');
        const empty = render({ status: 'draft', amount: null, accounts: [], lines: 0, reason: '' });
        expect(empty).toContain('—');
        expect(empty).toContain('Без основания');
        expect(empty).not.toContain('не сходится');
    });

    it('сторнированный называет номер сторно, сторно — исходный документ', () => {
        expect(render({ reversed: true, reversal: { id: 'r', number: '46' } })).toContain('документом № 46');
        expect(kindText({ kind: 'reversal', original: { id: 'o', number: '41' }, fromCash: true, fromAccrual: false })).toBe('Сторно к документу № 41 · из ДДС');
        expect(kindText({ kind: 'operation', original: null, fromCash: false, fromAccrual: true })).toContain(' · из ОПиУ');
    });
});

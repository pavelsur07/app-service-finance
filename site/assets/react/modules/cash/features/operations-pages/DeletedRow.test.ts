import { createElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';
import { DeletedRow } from './DeletedPage';
import type { DeletedItem } from './operationsPages.api';

const item: DeletedItem = {
    id: 'operation', deleted_by: null, deleted_at: '2026-12-29T09:27:00+03:00', occurred_at: '2026-12-26', amount: '100.00', currency: 'RUB', direction: 'OUTFLOW',
    account: 'Расчётный', categories: ['Аренда'], counterparty: null, description: null, transfer_id: null,
};
const render = (overrides: Partial<DeletedItem>, canWrite: boolean): string => renderToStaticMarkup(createElement(DeletedRow, {
    item: { ...item, ...overrides }, allRub: true, canWrite, busy: false, onRestore: () => undefined,
}));

describe('Действие в строке удалённой операции', () => {
    it('с правом записи — «Восстановить», без него — ничего', () => {
        expect(render({}, true)).toContain('>Восстановить</button>');
        expect(render({}, false)).not.toContain('<button');
    });

    it.each([true, false])('нога перевода ведёт на перевод и отдельно не восстанавливается (canWrite=%s)', (canWrite) => {
        const html = render({ transfer_id: 'transfer' }, canWrite);
        expect(html).toContain('href="/finance/cash-transfers/transfer"');
        expect(html).not.toContain('<button');
    });
});

it('displays the deletion author only if known', () => {
    expect(render({ deleted_by: 'owner@example.test' }, false)).toContain('owner@example.test');
    expect(render({}, false)).not.toContain('Система');
});

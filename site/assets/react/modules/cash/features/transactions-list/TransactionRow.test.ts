import { createElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';
import type { BalanceStatuses } from './useBalanceStatuses';
import { TransactionRow } from './TransactionRow';
import type { TransactionRow as Row } from './transactions.types';

const row: Row = {
    id: 'operation', occurred_at: '2026-12-19', amount: '100.00', currency: 'RUB',
    direction: 'OUTFLOW', account: { id: 'account', name: 'Расчётный счёт' },
    categories: ['Аренда'], category_id: 'rent', splits_count: 1, unallocated: false,
    matched_amount: null, project: null, center_id: null, counterparty: null, description: null,
    transfer_id: null, refund: null, pnl_status: 'done', pnl_reason: null, create_from: null,
    ai_suggestion: null, ai_auto_applied_confidence: null,
};
const noop = (): void => undefined;

function render(status: Row['pnl_status'], overrides: Partial<Row> = {}, balance?: BalanceStatuses): string {
    return renderToStaticMarkup(createElement(TransactionRow, {
        balance, row: { ...row, pnl_status: status, ...overrides }, tree: [], chooseCategory: noop,
        allRub: true, selected: false, canWrite: false, search: '', busy: false,
        onSelect: noop, onAccept: noop, onDismiss: noop, onAutoRule: noop, onCreateFrom: noop, onDelete: noop,
    }));
}

describe('Иконки ОПиУ в строке операции', () => {
    it('показывает залитый лист с галочкой и прежним доступным названием', () => {
        const html = render('done');
        expect(html).toContain('<span role="img" aria-label="Документы ОПиУ созданы на всю сумму" title="Документы ОПиУ созданы на всю сумму">');
        expect(html).toContain('<svg class="vf-ops-pnl-done" viewBox="0 0 24 24" aria-hidden="true">');
        expect(html).toContain('class="vf-ops-pnl-done__sheet"');
        expect(html).toContain('class="vf-ops-pnl-done__check"');
        expect(html).not.toContain('ti-file-check');
    });

    it.each([
        ['violated', 'ti-alert-triangle text-warning', 'Документ создан без полного маппинга категорий ОПиУ'],
        ['available', 'ti-file-plus text-secondary', 'Можно создать документ ОПиУ'],
    ] as const)('сохраняет контурную иконку и подпись %s', (status, icon, text) => {
        expect(render(status)).toContain(`class="ti ${icon}" role="img" aria-label="${text}" title="${text}"`);
    });

    it('сохраняет подсказку недоступности для чтения', () => {
        expect(render('unavailable')).toContain('title="ОПиУ недоступна">—</span>');
    });
});

it('не выводит ссылку под датой для несвязанных операций и переводов', () => {
    expect(render('done')).not.toContain('#refunds');
    expect(render('unavailable', { transfer_id: 'transfer' })).not.toContain('#refunds');
});

it.each([
    ['refund', 'reverse', 'Возврат', 'Сторно подтверждено'],
    ['partial', 'pending', 'Частичный возврат', 'Нужно решение по ОПиУ'],
    ['full', 'mixed', 'Возвращено полностью', 'Разные решения ОПиУ'],
    ['refund', 'exclude', 'Возврат', 'Не влияет на ОПиУ'],
    ['refund', 'keep', 'Возврат', 'Без сторно'],
] as const)('показывает связь %s и решение %s', (status, decision, label, result) => {
    const html = render('done', { refund: { status, decision } });
    expect(html).toContain(label);
    expect(html).toContain(result);
    expect(html).toContain('href="/finance/cash-transactions/operation#refunds"');
});

it('показывает статус обеих сторон перевода по его общему идентификатору', () => {
    const html = render('done', { transfer_id: 'pair' }, {
        pair: { status: 'posted', label: 'Проведено', url: '/balance/documents/doc', detail: null },
    });
    expect(html).toContain('Проведено');
    expect(html).toContain('href="/balance/documents/doc"');
});

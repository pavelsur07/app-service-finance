import { createElement, createRef } from 'react';
import type { ComponentProps } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';
import type { BudgetGridRow } from './budget-grid.types';
import { BudgetGridView } from './BudgetGridView';

const row: BudgetGridRow = {
    id: 'a', code: null, name: 'Продажи', level: 1, type: 'LEAF_INPUT', flow: 'income', format: 'MONEY', editable: true,
    values: { '2026-01': '100.00' }, total: '100.00', comments: {}, rule: null,
};
const noop = (): void => undefined;
const render = (props: Partial<ComponentProps<typeof BudgetGridView>>): string => renderToStaticMarkup(createElement(BudgetGridView, {
    months: ['2026-01'], rows: [{ row, hasChildren: false, collapsed: false }], canEdit: true, outdated: false, readOnlyHint: null,
    active: null, editing: null, invalidKeys: new Set<string>(), unsavedKeys: new Set<string>(), inputError: null, pasteMessage: null,
    warnings: [], lockedMessage: null, unsavedLabels: [], comment: null, commentBlocked: null, rejected: [], rejectedBlocked: true, onRejectedClose: noop, notice: null, fillPanel: null, loading: false, loadError: null,
    scrollerRef: createRef<HTMLDivElement>(), inputRef: createRef<HTMLInputElement>(), onReload: noop, onToggle: noop, onCellMouseDown: noop,
    onCellDoubleClick: noop, onCellContextMenu: noop, onGridKeyDown: noop, onPaste: noop, onEditChange: noop, onEditKeyDown: noop,
    onEditBlur: noop, onCommentChange: noop, onCommentSave: noop, onCommentCancel: noop, ...props,
}));

describe('BudgetGridView: неудачное обновление', () => {
    it('прежние суммы бледные и подписаны', () => {
        const html = render({ outdated: true, loadError: 'Нет связи.' });

        expect(html).toContain('Показаны прежние суммы');
        expect(html).toContain('opacity-50');
    });

    it('в режиме просмотра правку не обещает', () => {
        expect(render({ outdated: true, loadError: 'Нет связи.', canEdit: false })).not.toContain('правка недоступна');
        expect(render({ outdated: true, loadError: 'Нет связи.' })).toContain('правка недоступна');
    });

    it('во время повтора суммы всё ещё прежние', () => {
        const html = render({ outdated: true, loading: true });

        expect(html).toContain('Обновляю план');
        expect(html).toContain('opacity-50');
    });

    it('комментарий поверх прежних сумм не сохранить: с ним ушла бы старая сумма', () => {
        const comment = { rowId: 'a', month: '2026-01', title: 'Продажи', text: 'т' };

        expect(render({ outdated: true, comment })).toMatch(/<button[^>]*disabled=""[^>]*>Сохранить/);
        expect(render({ comment })).not.toMatch(/disabled=""[^>]*>Сохранить/);
    });

    it('комментарий к статье, ставшей недоступной, не сохранить: причина и черновик на экране', () => {
        const html = render({ comment: { title: 'Продажи', text: 'черновик' }, commentBlocked: 'Статья считается по правилу.' });

        expect(html).toContain('Статья считается по правилу.');
        expect(html).toContain('черновик');
        expect(html).toMatch(/<button[^>]*disabled=""[^>]*>Сохранить/);
    });

    it('отклонённые сервером правки перечислены со значениями', () => {
        const html = render({ rejected: [{ key: 'a', label: 'Продажи · январь: 700' }] });

        expect(html).toContain('data-budget-rejected');
        expect(html).toContain('Продажи · январь: 700');
        expect(html).toContain('по правилу');
        // Вариант закрыт целиком: причина — в сообщении о блокировке, правило ни при чём.
        expect(render({ rejected: [{ key: 'a', label: 'Продажи · январь: 700' }], lockedMessage: 'Вариант утверждён.' })).not.toContain('по правилу');
        // Только нечисловой ввод: статьи доступны, правило ни при чём.
        expect(render({ rejected: [{ key: 'a', label: 'Продажи · январь: «абв» — не число' }], rejectedBlocked: false })).not.toContain('по правилу');
        expect(render({})).not.toContain('data-budget-rejected');
    });

    it('актуальная сетка обычная', () => {
        expect(render({})).not.toContain('opacity-50');
    });
});

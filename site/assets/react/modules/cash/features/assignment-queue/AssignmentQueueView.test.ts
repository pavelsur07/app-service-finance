import { createElement, Fragment } from 'react';
import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import { AssignmentQueueView } from './AssignmentQueueView';
import type { AssignmentQueueViewProps } from './AssignmentQueueView';
import { PlanDialog } from './PlanDialog';
import { readQueue } from './queue';
import type { Batch, Plan, QueuePage, QueueRow } from './queue.types';

// Окно рисуется порталом в document, которого в тестах нет: проверяем содержимое и кнопки.
vi.mock('@/react/shared/ui/Modal', () => ({ Modal: ({ children, footer }: { children: ReactNode; footer: ReactNode }) => createElement(Fragment, null, children, footer) }));

const noop = (): void => undefined;
const row: QueueRow = {
    id: 'r1', status: 'unassigned', occurred_at: '2026-12-01', direction: 'OUTFLOW', currency: 'RUB', amount: '10.00', open_amount: '10.00', description: 'Реклама',
    account: { id: 'a', name: 'Счёт' }, counterparty: null, project_name: null, suggestions: [], conflict: false, processing: false, group: 'g',
};
const page = (patch: Partial<QueuePage> = {}): QueuePage => ({
    company_id: 'c', page: 1, limit: 50, total: 1, groups: [], rows: [row], import: null,
    summary: { statuses: [], open_count: 1, conflicts: 0, processing: 0, open_from: null }, ...patch,
} as QueuePage);
const last = { id: 'b', company_id: 'c', category: { id: 'k', name: 'Реклама' }, count: 1, totals: [], undone: false, rule_id: null } as unknown as Batch;

function render(patch: Partial<AssignmentQueueViewProps> = {}): string {
    return renderToStaticMarkup(createElement(AssignmentQueueView, {
        state: readQueue(patch.data === undefined ? '' : '?importId=i1'), data: page(), loading: false, error: null, invalid: false, canWrite: true, busy: false, foreign: false,
        applied: { items: [], resetHref: '/', onResetAll: noop }, registryHref: '/finance/cash-transactions/?importId=i1', notice: null, onNoticeClose: noop, last, onUndo: noop, onLastClose: noop,
        selection: new Map(), onClear: noop, rows: { loadingKey: null, revision: 0, rowsUrl: () => '', onToggle: noop, onToggleGroup: noop }, panel: null, onOpenPanel: noop,
        hrefFor: () => '/', onNavigate: noop, onReload: noop, ...patch,
    }));
}
const checkbox = (html: string): string => html.match(/<input[^>]*Выбрать операцию[^>]*>/)?.[0] ?? '';

describe('состояния очереди', () => {
    it('с правом записи строку можно выбрать, назначение — отменить', () => {
        const html = render();
        expect(checkbox(html)).toContain('type="checkbox"');
        expect(checkbox(html)).not.toContain('disabled');
        expect(html).toContain('Отменить');
    });
    it('только чтение: ни выбора, ни статьи, ни отмены', () => {
        const html = render({ canWrite: false });
        expect(html).toContain('Реклама');
        expect(html).not.toContain('type="checkbox"');
        expect(html).not.toContain('<aside');
        expect(html).not.toContain('Отменить');
    });
    it('закрытый период: причина видна, выбрать нельзя', () => {
        const html = render({ data: page({ rows: [{ ...row, status: 'locked' }], summary: { ...page().summary, open_from: '2026-12-05' } }) });
        expect(html).toContain('Период закрыт, открыт с');
        expect(checkbox(html)).toContain('disabled');
    });
    it('первая ошибка без данных: сообщение и повтор, строк нет', () => {
        const html = render({ data: null, error: 'Нет связи с сервером.' });
        expect(html).toContain('Нет связи с сервером.');
        expect(html).toContain('Повторить');
        expect(html).not.toContain('Выбрать операцию');
    });
    it('неверный фильтр предлагает сброс, а не повтор', () => {
        const html = render({ data: null, error: 'В адресе страницы неверный фильтр.', invalid: true });
        expect(html).toContain('Сбросить фильтры');
        expect(html).not.toContain('Повторить');
    });
    it('чужая компания: данных и отмены нет', () => {
        const html = render({ foreign: true });
        expect(html).toContain('Активна другая компания.');
        expect(html).not.toContain('Реклама');
    });
    it('старая загрузка: объясняет, почему пусто, и ведёт в список', () => {
        const html = render({ data: page({ rows: [], total: 0, import: { file_name: 'old.txt', source_rows: 5, created: 5, matched: 0, duplicates: 0, errors: 0, skipped: 0, deleted_later: 0, finished: true } as QueuePage['import'], summary: { ...page().summary, open_count: 0 } }) });
        expect(html).toContain('У старых загрузок связь с операциями не сохранена');
        expect(html).toContain('href="/finance/cash-transactions/"');
    });
});

describe('план назначения', () => {
    const plan = { id: 'p', category: { id: 'k', name: 'Реклама' }, totals: [], excluded: [], items: [{ id: '1', occurred_at: '2026-12-01', description: null, amount: '10.00', currency: 'RUB', direction: 'OUTFLOW', reversal: true }] } as unknown as Plan;
    const dialog = (patch: object = {}): string => renderToStaticMarkup(createElement(PlanDialog, { plan, busy: false, error: null, onConfirm: noop, onClose: noop, ...patch }));

    it('пока идёт запись, подтвердить второй раз нельзя', () => {
        expect(dialog({ busy: true })).toMatch(/<button[^>]*disabled=""[^>]*>Назначаю…/);
    });
    it('ответ не получен — «Повторить»; пустой состав не подтвердить', () => {
        expect(dialog({ error: 'Ответ не получен.' })).toContain('Повторить');
        expect(dialog({ plan: { ...plan, items: [] } })).toMatch(/<button[^>]*disabled=""[^>]*>Назначить \(0\)/);
    });
    it('предупреждает об обратном направлении', () => {
        expect(dialog()).toContain('Направление обратно направлению статьи: 1');
    });
});

it('hides the panel when everything is allocated', () => {
    const data = page({ rows: [], total: 0, summary: { ...page().summary, open_count: 0 } });
    expect(render({ data, selection: new Map([[row.id, row]]), panel: 'Дерево статей' })).not.toContain('Дерево статей');
});

it('warns for opposite selected operations even if excluded from the plan', () => {
    const plan = { category: { name: 'Статья' }, totals: [], excluded: [], items: [] } as unknown as Plan;
    const html = renderToStaticMarkup(createElement(PlanDialog, { plan, oppositeSelected: true, busy: false, error: null, onConfirm: noop, onClose: noop }));
    expect(html).toContain('противоположного направления');
});

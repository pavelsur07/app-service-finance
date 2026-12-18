import { describe, expect, it } from 'vitest';
import { journalHref, parseCell } from './cell';
import { exportSearch, isMonth, periodLabel, toggleId, toSearch, withMonthFrom, withMonthTo, withoutDimensions } from './filters';
import type { PlReportFilters } from './pl-report.types';
import { toggleRow, visibleRows } from './tree';

const refs = (...ids: string[]): { id: string; name: string }[] => ids.map((id) => ({ id, name: id }));
const filters: PlReportFilters = {
    from: '2026-02-10', to: '2026-07-15', grouping: 'quarter', layout: 'periods', show_meta: false, project_ids: null, center_ids: null,
};

describe('ячейка отчёта', () => {
    it.each([
        ['-1 234.50', 'MONEY', '(1 234,50)'],
        ['1 234.50', 'MONEY', '1 234,50'],
        ['0.00', 'MONEY', '0,00'],
        ['25.0 %', 'PERCENT', '25,0 %'],
        ['-12.5 %', 'PERCENT', '(12,5 %)'],
        ['1.5000', 'RATIO', '1,5000'],
        ['3.00', 'QTY', '3,00'],
    ] as const)('%s %s → %s', (raw, format, text) => {
        // Разделитель тысяч — неразрывный пробел (shared/format/amount), здесь он обычный для читаемости.
        expect(parseCell(raw, format)?.text.replace(/\s/g, ' ')).toBe(text);
    });

    it('без значения — пусто', () => {
        expect(parseCell(undefined, 'MONEY')).toBeNull();
        expect(parseCell('—', 'MONEY')).toBeNull();
    });
});

describe('переход в журнал операций', () => {
    const row = { id: 'cat-1', code: 'SALES', name: 'Продажи', level: 2, type: 'LEAF_INPUT', format: 'MONEY', values: {}, drill: true } as const;
    const column = { id: 'p1', label: '2026-08', is_shared: false, journal: { dateFrom: '2026-08-01', dateTo: '2026-08-31', status: 'ACTIVE' }, journal_skip: [] };

    it('сумма — ссылка с фильтрами колонки, статьёй и вложенными', () => {
        expect(journalHref('/documents/operations', row, column, parseCell('-1 234.50', 'MONEY')))
            .toBe('/documents/operations?dateFrom=2026-08-01&dateTo=2026-08-31&status=ACTIVE&category=cat-1&includeChildren=1');
    });

    it('нет ссылки: формула, колонка без отбора журнала, операции вне отчёта, ноль, пусто', () => {
        expect(journalHref('/j', { ...row, drill: false }, column, parseCell('5.00', 'MONEY'))).toBeNull();
        expect(journalHref('/j', row, { ...column, journal: null }, parseCell('5.00', 'MONEY'))).toBeNull();
        expect(journalHref('/j', row, { ...column, journal_skip: ['cat-1'] }, parseCell('5.00', 'MONEY'))).toBeNull();
        expect(journalHref('/j', row, column, parseCell('0.00', 'MONEY'))).toBeNull();
        expect(journalHref('/j', row, column, parseCell('-0.00', 'MONEY'))).toBeNull();
        expect(journalHref('/j', row, column, null)).toBeNull();
    });
});

describe('дерево статей', () => {
    const rows = [
        { id: 'a', level: 1 }, { id: 'a1', level: 2 }, { id: 'a11', level: 3 }, { id: 'a2', level: 2 }, { id: 'b', level: 1 },
    ];
    const ids = (expanded: ReadonlySet<string>): string[] => visibleRows(rows, expanded).map(({ row }) => row.id);

    it('открывается свёрнутым до корневых', () => {
        expect(ids(new Set())).toEqual(['a', 'b']);
        expect(visibleRows(rows, new Set()).map(({ hasChildren }) => hasChildren)).toEqual([true, false]);
    });

    it('раскрывает один уровень, сворачивает всю ветку', () => {
        const first = toggleRow(rows, new Set(), 'a');
        expect(ids(first)).toEqual(['a', 'a1', 'a2', 'b']);
        const second = toggleRow(rows, first, 'a1');
        expect(ids(second)).toEqual(['a', 'a1', 'a11', 'a2', 'b']);
        const closed = toggleRow(rows, second, 'a');
        expect(ids(toggleRow(rows, closed, 'a'))).toEqual(['a', 'a1', 'a2', 'b']);
    });
});

describe('фильтры', () => {
    it.each([
        ['2026-02-10', '2026-02-28', 'Февраль 2026'],
        ['2026-02-10', '2026-07-15', 'Февраль – Июль 2026'],
        ['2025-12-15', '2026-02-10', 'Декабрь 2025 – Февраль 2026'],
        ['2025-02-01', '2026-02-28', 'Февраль 2025 – Февраль 2026'],
    ])('подпись периода %s..%s', (from, to, label) => {
        expect(periodLabel(from, to)).toBe(label);
    });

    it('месяцы дают точные даты и не переворачивают период', () => {
        expect(withMonthFrom(filters, '2026-03')).toEqual({ from: '2026-03-01', to: '2026-07-15' });
        expect(withMonthFrom(filters, '2028-02')).toEqual({ from: '2028-02-01', to: '2028-02-29' });
        expect(withMonthTo(filters, '2026-04')).toEqual({ from: '2026-02-10', to: '2026-04-30' });
        expect(withMonthTo(filters, '2025-11')).toEqual({ from: '2025-11-01', to: '2025-11-30' });
    });

    it('недобранный год — не месяц', () => {
        expect(['0002-03', '0202-03', '', '2026-13'].some(isMonth)).toBe(false);
        expect(['1999-12', '2026-03'].every(isMonth)).toBe(true);
    });

    it('флажки: все выбранные — без ограничения, ни одного — пустой выбор', () => {
        const all = refs('p1', 'p2');
        expect(toggleId(null, 'p1', all)).toEqual(['p2']);
        expect(toggleId(['p2'], 'p1', all)).toBeNull();
        expect(toggleId(['p2'], 'p2', all)).toEqual([]);
    });

    it('адрес — с прежними именами параметров', () => {
        const search = new URLSearchParams(toSearch({ ...filters, show_meta: true, center_ids: [] }, refs('p1', 'p2'), refs('c1')));
        expect([...search.entries()]).toEqual([
            ['from', '2026-02-10'], ['to', '2026-07-15'], ['grouping', 'quarter'], ['layout', 'periods'], ['show_meta', '1'],
            ['projectFiltersPresent', '1'], ['projectDirectionIds[]', 'p1'], ['projectDirectionIds[]', 'p2'],
            ['responsibilityCenterFiltersPresent', '1'],
        ]);
        expect(toSearch(filters, [], [])).toBe('?from=2026-02-10&to=2026-07-15&grouping=quarter&layout=periods');
    });

    it('для другой компании отбор по проектам и ЦФО снимается', () => {
        expect(withoutDimensions('?from=2026-02-10&layout=projects&projectFiltersPresent=1&projectDirectionIds%5B%5D=p1&projectDirectionId=p1')).toBe('?from=2026-02-10&layout=projects');
    });

    it('выгрузка — с датами экрана, остальные параметры адреса как есть', () => {
        expect(exportSearch('', filters)).toBe('?from=2026-02-10&to=2026-07-15');
        expect(exportSearch('?projectDirectionId=p1&from=bad', filters)).toBe('?projectDirectionId=p1&from=2026-02-10&to=2026-07-15');
    });
});

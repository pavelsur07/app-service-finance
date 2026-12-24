import { createElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { expect, it } from 'vitest';
import type { PlReport, PlReportRow } from './pl-report.types';
import { PlReportTable } from './PlReportTable';

const profit: PlReportRow = {
    id: 'net', name: 'Чистая прибыль', code: 'NET_PROFIT', level: 1, type: 'KPI',
    format: 'MONEY', values: { _total: '-1 250.00' }, drill: false,
};

function render(rows: PlReportRow[], expanded = new Set<string>()): string {
    const report: PlReport = {
        rows, warnings: [], journal_hint: null, centers: [], projects: [],
        filters: { from: '2026-01-01', to: '2026-01-31', grouping: 'month', layout: 'projects', project_ids: null, center_ids: null, show_meta: true },
        columns: [{ id: '_total', label: 'Итого', is_shared: false, journal: null, journal_skip: [] }],
    };

    return renderToStaticMarkup(createElement(PlReportTable, {
        report, expanded, onExpandedChange: () => undefined, journalUrl: '/documents/operations', showMeta: true,
    }));
}

it('выделяет только корневую чистую прибыль и сохраняет строки после неё', () => {
    const last = { ...profit, id: 'other', name: 'Распределение', code: null };
    const html = render([profit, last]);
    expect(html.match(/report-closing/g)).toHaveLength(1);
    expect(html).toContain('Распределение');
    expect(html).toContain('(1 250,00)');
    expect(html).toContain('data-report-total');
    expect(html.match(/class="pl-meta"/g)).toHaveLength(6);
    expect(html).toContain('Изменить ширину столбца');
    expect(render([last])).not.toContain('report-closing');
    expect(render([])).toContain('Нет строк отчёта');
});

it('не закрепляет вложенную статью с кодом NET_PROFIT', () => {
    const parent = { ...profit, id: 'group', name: 'Группа', code: null };
    const html = render([parent, { ...profit, level: 2 }], new Set([parent.id]));
    expect(html).toContain('Чистая прибыль');
    expect(html).not.toContain('report-closing');
});

it('оформляет группы и финансовые итоги без добавления строк или изменения суммы', () => {
    const group = { ...profit, id: 'group', name: 'Группа', code: null };
    const html = render([group, { ...profit, level: 2 }]);
    expect(html).toContain('class="report-grid"');
    expect(html).toContain('aria-expanded="false"');
    expect(html).toContain('fw-bold');
    expect(html).not.toContain('report-closing');
    for (const code of ['GROSS_PROFIT', 'EBITDA', 'CM4', 'NET_PROFIT']) {
        const row = render([{ ...profit, code, values: { _total: '-123456789012.34' } }]);
        expect(row).toContain('report-result');
        expect(row.includes('report-closing')).toBe(code === 'NET_PROFIT');
        expect(row).toContain('(123 456 789 012,34)');
    }
    expect(render([{ ...profit, code: 'EBITDAK' }])).not.toContain('report-result');
});

import { createElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';
import type { Report } from './report.types';
import { sections } from './reportTree';
import { ReportSummary } from './ReportSummary';

const base: Report = {
    today: '2026-12-31', date: '2026-12-31', currency: 'RUB', digits: 2, initialized: true, startDate: '2026-01-01', started: true,
    permissions: { manage: true, prepare: true }, asset: '10000040', passive: '10000040', difference: '0',
    compare: { date: '2026-11-30', started: true, asset: '10000000', passive: '10000140' }, drafts: 0, sync: null, rows: [],
};
const clean = { connected: true, pending: 0, issues: 0, oldSnapshots: 0, oldSnapshotDate: null, checked: '14:05' };
const render = (over: Partial<Report>): string => {
    const report = { ...base, ...over };

    return renderToStaticMarkup(createElement(ReportSummary, { report, sections: sections(report, [], new Set()) })).replaceAll('\u00a0', ' ').replaceAll('\u202f', ' ');
};

describe('ReportSummary', () => {
    it('равенство, итоги и изменение сторон', () => {
        const html = render({});
        expect(html).toContain('Актив и пассив равны');
        expect(html).toContain('100 000,40 ₽');
        expect(html).toContain('+0,40 с 30.11.2026');
        expect(html).toContain('−1,00 с 30.11.2026');
        expect(html).not.toContain('is-bad');
        expect(html).not.toContain('чернов');
    });

    it('расхождение — красным и до копейки, по серверной разнице', () => {
        const html = render({ difference: '40' });
        expect(html).toContain('is-bad');
        expect(html).toContain('<dt>Расхождение</dt><dd>0,40 ₽</dd>');
        expect(html).toContain('Актив больше пассива');
        expect(render({ difference: '-40' })).toMatch(/0,40 ₽.*Пассив больше актива/s);
    });

    it('черновики ведут в список по дату отчёта', () => {
        expect(render({ drafts: 2 })).toMatch(/href="\/balance\/journal\?status=draft&amp;to=2026-12-31">2 черновика не учтены/);
    });

    it('синхронизация: чисто, не подключена, проблемы, нет права', () => {
        expect(render({ sync: clean })).toContain('Проводки обработаны, проверено в 14:05');
        expect(render({ sync: { ...clean, connected: false } })).toContain('Автопроведение не подключено');
        const html = render({ sync: { ...clean, issues: 3, oldSnapshots: 2 } });
        expect(html).toContain('Требуют внимания: 3. Остатки 2 складов — за более раннюю дату.');
        expect(html).not.toContain('В обработке');
        expect(html).not.toContain('Проводки обработаны');
        expect(render({ sync: { ...clean, oldSnapshots: 1, oldSnapshotDate: '2026-12-28' } })).toContain('Остатки одного склада — за 28.12.2026.');
        expect(render({})).not.toContain('/balance/sync');
    });

    it('на дату сравнения учёт не начат — пояснение без изменения', () => {
        const html = render({ compare: { date: '2025-12-31', started: false, asset: null, passive: null } });
        expect(html).toContain('На 31.12.2025 учёт ещё не начат');
        expect(html).not.toContain('с 31.12.2025');
    });
});

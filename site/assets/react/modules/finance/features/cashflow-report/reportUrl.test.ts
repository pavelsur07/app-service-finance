import { describe, expect, it } from 'vitest';
import { picked, reportUrl } from './reportUrl';

describe('Адрес отчёта ДДС', () => {
    const base = { from: '2026-02-10', to: '2026-07-15', group: 'quarter' };

    it('сохраняет точный период и старый ЦФО при смене вида', () => {
        expect(reportUrl({ ...base, responsibilityCenterId: 'old' }, { view: 'currencies' }))
            .toBe('?from=2026-02-10&to=2026-07-15&group=quarter&responsibilityCenterId=old&view=currencies');
    });

    it('меняет старый ЦФО на явный пустой выбор, сохраняя проекты', () => {
        const query = new URLSearchParams(reportUrl({ ...base, responsibilityCenterId: 'old', projectDirectionIds: ['a', 'b'] }, { responsibilityCenterIds: [] }));
        expect(query.has('responsibilityCenterId')).toBe(false);
        expect(query.get('responsibilityCenterFiltersPresent')).toBe('1');
        expect(query.getAll('projectDirectionIds[]')).toEqual(['a', 'b']);
    });

    it('«Все» — без перечня id: иначе в старой ссылке не было бы новых проектов и ЦФО', () => {
        const filtered = { ...base, projectDirectionIds: ['a'], responsibilityCenterId: 'old' };
        expect(reportUrl(filtered, { projectDirectionIds: undefined, responsibilityCenterIds: undefined }))
            .toBe('?from=2026-02-10&to=2026-07-15&group=quarter');
    });

    it('«Все» по одному измерению: признак отбора от сервера не остаётся без списка, второй отбор на месте', () => {
        const server = { ...base, projectFiltersPresent: 1, projectDirectionIds: ['a'], responsibilityCenterFiltersPresent: 1, responsibilityCenterIds: ['c'] };
        const query = new URLSearchParams(reportUrl(server, { projectDirectionIds: undefined }));
        expect(query.has('projectFiltersPresent')).toBe(false);
        expect(query.getAll('responsibilityCenterIds[]')).toEqual(['c']);
        expect(query.getAll('responsibilityCenterFiltersPresent')).toEqual(['1']);
        const allCenters = new URLSearchParams(reportUrl(server, { responsibilityCenterIds: undefined }));
        expect(allCenters.has('responsibilityCenterFiltersPresent')).toBe(false);
        expect(allCenters.getAll('projectDirectionIds[]')).toEqual(['a']);
        expect(reportUrl({ ...base, projectFiltersPresent: 1, projectDirectionIds: [] }, { projectDirectionIds: undefined }))
            .toBe('?from=2026-02-10&to=2026-07-15&group=quarter');
    });

    it('передаёт пустой выбор проектов отдельно от отсутствующего фильтра', () => {
        expect(reportUrl(base, { projectDirectionIds: [] })).toContain('projectFiltersPresent=1');
        expect(reportUrl({ ...base, reconcile: 'dashboard', activity: 'all', currency: 'USD' }, { group: 'year' }))
            .toBe('?from=2026-02-10&to=2026-07-15&group=year&reconcile=dashboard&activity=all&currency=USD');
    });
});

it('выбор из списка: все — без отбора, ни одного — пустой отбор', () => {
    expect(picked(['a', 'b'], 2)).toBeUndefined();
    expect(picked(['a'], 2)).toEqual(['a']);
    expect(picked([], 2)).toEqual([]);
});

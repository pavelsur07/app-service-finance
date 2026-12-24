import { describe, expect, it } from 'vitest';
import { isSelectionActive, reportUrl } from './reportUrl';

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

    it('передаёт пустой выбор проектов отдельно от отсутствующего фильтра', () => {
        expect(reportUrl(base, { projectDirectionIds: [] })).toContain('projectFiltersPresent=1');
        expect(reportUrl({ ...base, reconcile: 'dashboard', activity: 'all', currency: 'USD' }, { group: 'year' }))
            .toBe('?from=2026-02-10&to=2026-07-15&group=year&reconcile=dashboard&activity=all&currency=USD');
    });
});

it('отличает пустой отбор от всех значений даже при пустом справочнике', () => {
    expect(isSelectionActive([], 0)).toBe(true);
    expect(isSelectionActive(undefined, 0)).toBe(false);
    expect(isSelectionActive(['a'], 1)).toBe(false);
    expect(isSelectionActive(['a'], 2)).toBe(true);
});

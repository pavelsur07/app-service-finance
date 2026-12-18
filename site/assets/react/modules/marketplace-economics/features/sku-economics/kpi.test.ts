import { describe, expect, it } from 'vitest';
import { kpiGroups } from './kpi';

describe('Карточки отчёта', () => {
    it('показывают выручку и все доступные уровни СМ, без дубликатов', () => {
        for (const allocated of [true, false]) {
            const { main, extra } = kpiGroups(allocated);
            const keys = [...main, ...extra].map(({ key }) => key);
            expect(main.map(({ key }) => key)).toEqual(allocated
                ? ['revenue', 'md1', 'md2', 'full']
                : ['revenue', 'total_costs', 'md1', 'md2']);
            expect(keys.includes('full')).toBe(allocated);
            expect(keys).toEqual(expect.arrayContaining(['returns_amount', 'cost_price', 'commission', 'ads', 'total_costs']));
            expect(new Set(keys).size).toBe(keys.length);
        }
    });
});

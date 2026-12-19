import { describe, expect, it } from 'vitest';
import { dashboardPresets, readDashboardPeriod, dashboardSearch } from './period';

describe('период дашборда', () => {
    it('сохраняет полную неделю и месяц UTC, включая переход года', () => {
        const presets = dashboardPresets(new Date('2027-01-03T23:59:00Z'));
        expect(presets.find((p) => p.preset === 'week')).toMatchObject({ from: '2026-12-28', to: '2027-01-03' });
        expect(presets.find((p) => p.preset === 'month')).toMatchObject({ from: '2027-01-01', to: '2027-01-31' });
        expect(presets.find((p) => p.preset === 'day')).toMatchObject({ from: '2027-01-03', to: '2027-01-03' });
    });

    it('сохраняет старые адреса и валюту, переключает preset и from/to атомарно', () => {
        const state = readDashboardPeriod('?preset=week&currency=USD', 'month');
        expect(state.preset).toBe('week');
        expect(dashboardSearch({ ...state, customFrom: '2026-12-01', customTo: '2026-12-31' })).toBe('?currency=USD&from=2026-12-01&to=2026-12-31');
        expect(dashboardSearch({ ...state, preset: 'day' })).toBe('?currency=USD&preset=day');
        expect(readDashboardPeriod('', 'day').preset).toBe('day');
    });
});

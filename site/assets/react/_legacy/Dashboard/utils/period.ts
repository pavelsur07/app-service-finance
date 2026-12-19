import { PRESETS } from './routing';
import { buildMonthPresets, buildPeriodPresets, toDateStr } from '@/react/shared/period/periodPresets';
import type { PeriodPreset } from '@/react/shared/period/periodPresets';

type DashboardPreset = typeof PRESETS[number];
interface DashboardPeriodPreset extends PeriodPreset {
    preset?: DashboardPreset;
}
interface DashboardPeriod {
    preset: string;
    customFrom: string;
    customTo: string;
    search: string;
}

/** Семантика Analytics PeriodResolver — UTC, текущая неделя и месяц целиком. */
export function dashboardPresets(base: Date = new Date()): DashboardPeriodPreset[] {
    const day = new Date(base.getUTCFullYear(), base.getUTCMonth(), base.getUTCDate());
    const today = toDateStr(day);
    const sunday = toDateStr(new Date(day.getFullYear(), day.getMonth(), day.getDate() + (7 - day.getDay()) % 7));
    const month = buildMonthPresets(day)[0];

    return [
        { preset: 'day', label: 'Сегодня', from: today, to: today },
        ...buildPeriodPresets(day).map((p): DashboardPeriodPreset => {
            if (p.label === 'Эта неделя') return { ...p, preset: 'week', to: sunday };
            if (p.label === 'Этот месяц') return { ...month, preset: 'month' };

            return p;
        }),
    ];
}

export function readDashboardPeriod(search: string, defaultPreset: string): DashboardPeriod {
    const query = new URLSearchParams(search);
    const preset = PRESETS.find((p) => p === query.get('preset')) ?? PRESETS.find((p) => p === defaultPreset) ?? 'month';

    return { preset, customFrom: query.get('from') ?? '', customTo: query.get('to') ?? '', search };
}

export function dashboardSearch(state: DashboardPeriod): string {
    const query = new URLSearchParams(state.search);
    for (const key of ['preset', 'from', 'to']) query.delete(key);
    if (state.customFrom && state.customTo) {
        query.set('from', state.customFrom);
        query.set('to', state.customTo);
    } else {
        query.set('preset', state.preset);
    }

    return '?' + query.toString();
}

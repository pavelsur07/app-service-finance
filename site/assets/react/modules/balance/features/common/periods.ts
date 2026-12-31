import { formatDateRu } from '@/react/shared/period/periodPresets';
import { monthStart, nextDay, previousMonthEnd, previousQuarterEnd, yearStart } from './dates';
import { query } from './query';

export interface Period {
    from: string;
    to: string;
}

/** Быстрые периоды; «этот …» — от начала по сегодня. */
export function periods(today: string): (Period & { label: string })[] {
    const lastMonth = previousMonthEnd(today);

    return [
        { label: 'Этот месяц', from: monthStart(today), to: today },
        { label: 'Прошлый месяц', from: monthStart(lastMonth), to: lastMonth },
        { label: 'Этот квартал', from: nextDay(previousQuarterEnd(today)), to: today },
        { label: 'С начала года', from: yearStart(today), to: today },
    ];
}

/** Быстрый период с этими датами; в январе «этот месяц», квартал и год совпадают — берётся первый. */
export const findPeriod = ({ from, to }: Period, today: string): string | null => periods(today).find((item) => item.from === from && item.to === to)?.label ?? null;

/** «Этот месяц: 01.12 – 31.12.2026» или «05.12.2026 – 20.12.2026». */
export function periodLabel(period: Period, today: string): string {
    const name = findPeriod(period, today);
    const [from, to] = [formatDateRu(period.from), formatDateRu(period.to)];

    return name === null ? `${from} – ${to}` : `${name}: ${from.slice(0, 5)} – ${to}`;
}

/** Подписи остатков на начало и конец; у одного дня даты совпали бы. */
export const balanceLabels = (from: string, to: string): [string, string] => (from === to ? ['На начало дня', 'На конец дня'] : [`На ${formatDateRu(from)}`, `На ${formatDateRu(to)}`]);

/** Карточка счёта или статьи за период. */
export const cardUrl = (kind: 'accounts' | 'articles', id: string, { from, to }: Period, direction: '' | 'increase' | 'decrease' = ''): string =>
    `/balance/${kind}/${encodeURIComponent(id)}/card${query({ from, to, direction })}`;

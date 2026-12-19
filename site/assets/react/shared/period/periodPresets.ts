/**
 * Пресеты периода DS «Ваш Финдир» — тот же набор и те же границы, что
 * `templates/partials/_period_presets.html.twig` (фильтр «Транзакции ДДС»):
 * «Этот …» и «Квартал» — от начала периода по сегодня.
 */
export interface PeriodPreset {
    label: string;
    from: string;
    to: string;
}

export function toDateStr(d: Date): string {
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

/** `2026-11-09` → `09.11.2026`; пустое и некорректное — как есть. */
export function formatDateRu(date: string): string {
    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(date);

    return match ? `${match[3]}.${match[2]}.${match[1]}` : date;
}

export function buildPeriodPresets(base: Date = new Date()): PeriodPreset[] {
    const today = new Date(base.getFullYear(), base.getMonth(), base.getDate());
    const day = (offset: number): Date => new Date(today.getFullYear(), today.getMonth(), today.getDate() + offset);

    const daysFromMonday = (today.getDay() + 6) % 7;
    const weekStart = day(-daysFromMonday);
    const quarterStartMonth = Math.floor(today.getMonth() / 3) * 3;

    return [
        { label: 'Вчера', from: toDateStr(day(-1)), to: toDateStr(day(-1)) },
        { label: 'Эта неделя', from: toDateStr(weekStart), to: toDateStr(today) },
        { label: 'Прошлая неделя', from: toDateStr(day(-daysFromMonday - 7)), to: toDateStr(day(-daysFromMonday - 1)) },
        { label: 'Этот месяц', from: toDateStr(new Date(today.getFullYear(), today.getMonth(), 1)), to: toDateStr(today) },
        {
            label: 'Прошлый месяц',
            from: toDateStr(new Date(today.getFullYear(), today.getMonth() - 1, 1)),
            to: toDateStr(new Date(today.getFullYear(), today.getMonth(), 0)),
        },
        { label: 'Квартал', from: toDateStr(new Date(today.getFullYear(), quarterStartMonth, 1)), to: toDateStr(today) },
    ];
}

/** Период по умолчанию — «Этот месяц» (с 1-го по сегодня), как пресет. */
export function defaultPeriod(base: Date = new Date()): PeriodPreset {
    const preset = buildPeriodPresets(base).find((p) => p.label === 'Этот месяц');
    if (preset === undefined) {
        throw new Error('Пресет «Этот месяц» не найден');
    }

    return preset;
}

export type PeriodMode = 'date' | 'month' | 'month-range';

export function buildMonthPresets(base: Date = new Date(), range = false): PeriodPreset[] {
    const year = base.getFullYear();
    const month = base.getMonth();
    const start = (offset: number): string => toDateStr(new Date(year, month + offset, 1));
    const end = (offset: number): string => toDateStr(new Date(year, month + offset + 1, 0));

    return [
        { label: 'Этот месяц', from: start(0), to: end(0) },
        { label: 'Прошлый месяц', from: start(-1), to: end(-1) },
        ...(range ? [
            { label: 'Последние 3 месяца', from: start(-2), to: end(0) },
            { label: 'Последние 6 месяцев', from: start(-5), to: end(0) },
            { label: 'С начала года', from: toDateStr(new Date(year, 0, 1)), to: end(0) },
        ] : []),
    ];
}

const MONTH_PATTERN = /^[12]\d{3}-(0[1-9]|1[0-2])$/;

export function changeMonthDraft(boundary: 'from' | 'to', value: string, draft: { from: string; to: string }): { from: string; to: string } {
    const next = { ...draft, [boundary]: value };
    if (MONTH_PATTERN.test(next.from) && MONTH_PATTERN.test(next.to) && next.from > next.to) {
        return { from: value, to: value };
    }

    return next;
}

export interface PeriodDraftOptions {
    optional?: boolean;
    original?: { from: string; to: string };
    maxDays?: number;
    monthLimits?: { min: string; max: string };
}

export function resolvePeriodDraft(mode: PeriodMode, from: string, to: string, options: PeriodDraftOptions = {}): { from: string; to: string } | null {
    const { optional, original, maxDays, monthLimits } = options;
    if (mode !== 'date') {
        const endMonth = mode === 'month' ? from : to;
        if (!MONTH_PATTERN.test(from) || !MONTH_PATTERN.test(endMonth) || from > endMonth || (monthLimits && (from < monthLimits.min || endMonth > monthLimits.max))) {
            return null;
        }
        const [year, month] = endMonth.split('-').map(Number);

        // Отчёт может быть открыт со старой ссылкой на часть месяца.
        return {
            from: mode === 'month-range' && original?.from.slice(0, 7) === from ? original.from : from + '-01',
            to: mode === 'month-range' && original?.to.slice(0, 7) === endMonth ? original.to : toDateStr(new Date(year, month, 0)),
        };
    }

    const valid = (value: string): boolean => /^[12]\d{3}-\d{2}-\d{2}$/.test(value) && !Number.isNaN(Date.parse(value)) && new Date(value).toISOString().slice(0, 10) === value;
    if ((!from && !to) || (!optional && (!from || !to)) || (from && !valid(from)) || (to && !valid(to)) || (from && to && from > to)) {
        return null;
    }

    if (maxDays !== undefined && from && to && (Date.parse(to) - Date.parse(from)) / 86_400_000 + 1 > maxDays) {
        return null;
    }

    return { from, to };
}

import { describe, expect, it } from 'vitest';
import { buildPeriodPresets, defaultPeriod, formatDateRu, buildMonthPresets, resolvePeriodDraft, changeMonthDraft } from './periodPresets';

const ranges = (base: Date): Record<string, string> => Object.fromEntries(
    buildPeriodPresets(base).map((p) => [p.label, `${p.from}..${p.to}`]),
);

describe('buildPeriodPresets', () => {
    it('считает границы как Twig-пресеты ДДС (понедельник, 09.11.2026)', () => {
        expect(ranges(new Date(2026, 10, 9))).toEqual({
            'Вчера': '2026-11-08..2026-11-08',
            'Эта неделя': '2026-11-09..2026-11-09',
            'Прошлая неделя': '2026-11-02..2026-11-08',
            'Этот месяц': '2026-11-01..2026-11-09',
            'Прошлый месяц': '2026-10-01..2026-10-31',
            'Квартал': '2026-10-01..2026-11-09',
        });
    });

    it('воскресенье — конец недели, переход через год', () => {
        expect(ranges(new Date(2027, 0, 3))).toMatchObject({
            'Вчера': '2027-01-02..2027-01-02',
            'Эта неделя': '2026-12-28..2027-01-03',
            'Прошлая неделя': '2026-12-21..2026-12-27',
            'Прошлый месяц': '2026-12-01..2026-12-31',
            'Квартал': '2027-01-01..2027-01-03',
        });
    });
});

describe('formatDateRu', () => {
    it('переводит ISO в ДД.ММ.ГГГГ, прочее оставляет', () => {
        expect(formatDateRu('2026-11-09')).toBe('09.11.2026');
        expect(formatDateRu('')).toBe('');
    });
});

describe('defaultPeriod', () => {
    it('этот месяц по сегодня', () => {
        expect(defaultPeriod(new Date(2026, 10, 9))).toMatchObject({ from: '2026-11-01', to: '2026-11-09' });
    });
});

describe('месячные периоды', () => {
    it('включает весь високосный февраль и предыдущий январь', () => {
        expect(buildMonthPresets(new Date(2024, 1, 15))).toEqual([
            { label: 'Этот месяц', from: '2024-02-01', to: '2024-02-29' },
            { label: 'Прошлый месяц', from: '2024-01-01', to: '2024-01-31' },
        ]);
    });

    it('отклоняет неполный год и обратный диапазон', () => {
        expect(resolvePeriodDraft('month-range', '0002-01', '2026-02')).toBeNull();
        expect(resolvePeriodDraft('month-range', '2026-03', '2026-02')).toBeNull();
        expect(resolvePeriodDraft('month-range', '2024-01', '2024-02')).toEqual({ from: '2024-01-01', to: '2024-02-29' });
        expect(resolvePeriodDraft('month', '2024-02', '')).toEqual({ from: '2024-02-01', to: '2024-02-29' });
    });

    it('разрешает одну границу только для необязательного периода', () => {
        expect(resolvePeriodDraft('date', '', '2026-01-01')).toBeNull();
        expect(resolvePeriodDraft('date', '', '2026-01-01', { optional: true })).toEqual({ from: '', to: '2026-01-01' });
    });
});

describe('месячные границы старой ссылки', () => {
    it('сохраняет неизменённую неполную границу отчёта ОПиУ', () => {
        expect(resolvePeriodDraft('month-range', '2026-03', '2026-07', { original: { from: '2026-02-10', to: '2026-07-15' } })).toEqual({ from: '2026-03-01', to: '2026-07-15' });
        expect(resolvePeriodDraft('month-range', '2026-02', '2026-04', { original: { from: '2026-02-10', to: '2026-07-15' } })).toEqual({ from: '2026-02-10', to: '2026-04-30' });
    });
});

describe('выбор границ месяцев', () => {
    it('как прежний ОПиУ, сдвигает противоположную границу только у полного месяца', () => {
        expect(changeMonthDraft('from', '2028-02', { from: '2026-02', to: '2026-07' })).toEqual({ from: '2028-02', to: '2028-02' });
        expect(changeMonthDraft('to', '2025-11', { from: '2026-02', to: '2026-07' })).toEqual({ from: '2025-11', to: '2025-11' });
        expect(changeMonthDraft('to', '0002-01', { from: '2026-02', to: '2026-07' })).toEqual({ from: '2026-02', to: '0002-01' });
    });
});

it('учитывает обе границы в лимите 366 дней для дашборда и проверки правил', () => {
    expect(resolvePeriodDraft('date', '2024-01-01', '2024-12-31', { maxDays: 366 })).toEqual({ from: '2024-01-01', to: '2024-12-31' });
    expect(resolvePeriodDraft('date', '2024-01-01', '2025-01-01', { maxDays: 366 })).toBeNull();
});

it('ограничивает месяцы диапазоном API проверки данных', () => {
    expect(resolvePeriodDraft('month', '2019-12', '', { monthLimits: { min: '2020-01', max: '2100-12' } })).toBeNull();
    expect(resolvePeriodDraft('month-range', '2020-01', '2101-01', { monthLimits: { min: '2020-01', max: '2100-12' } })).toBeNull();
});

import { describe, expect, it } from 'vitest';
import { formatMetric, periodLabel, printScope, selectionRows, selectedQuery, tableMetrics, totalLabel } from './plan-fact';
import type { FilterOption, PlanFactCell } from './plan-fact.types';

const options: FilterOption[] = [
    { id: 'parent', name: 'Родитель', level: 1, selected: true },
    { id: 'child', name: 'Дочерний', level: 2, selected: false },
    { id: 'other', name: 'Другой', level: 1, selected: false },
];
const cell: PlanFactCell = { plan: '1000.00', fact: '525.00', diff: '-475.00', percent: '-47.5', significant: true };

describe('план–факт', () => {
    it('подпись для печати: вариант, проект и ЦФО; несколько выбранных — по названиям', () => {
        const version = { id: 'v', name: 'План', status: 'approved' as const, statusLabel: 'Утверждён', year: 2027, copiedFromId: null, updatedAt: '' };
        const data = { version, projectOptions: options, projectLabel: 'Другой', centerOptions: options, centerLabel: 'Все' };
        const only = (...ids: string[]): FilterOption[] => options.map((option) => ({ ...option, selected: ids.includes(option.id) }));
        expect(printScope({ ...data, projectOptions: only('other') })).toBe('Вариант: План · Утверждён · Проект: Другой · ЦФО: Все');
        expect(printScope({ ...data, projectOptions: only('child', 'other'), projectLabel: '2 из 3' })).toContain('Проект: Дочерний, Другой · ЦФО: Все');
        expect(printScope({ ...data, projectOptions: only('parent').slice(0, 1), projectLabel: 'Все' })).toContain('Проект: Все · ЦФО: Все');
        expect(printScope({ ...data, projectOptions: [], centerOptions: [] })).toBe('Вариант: План · Утверждён');
    });

    it('сохраняет знак прибыли, точность и отсутствие сравнения', () => {
        expect(formatMetric(cell, 'MONEY', 'diff')).toBe('−475');
        expect(formatMetric({ ...cell, diff: '0.5000' }, 'PERCENT', 'diff')).toBe('+0,5 п. п.');
        expect(formatMetric(cell, 'MONEY', 'percent')).toBe('−47,5 %');
        expect(formatMetric({ ...cell, fact: null }, 'MONEY', 'fact')).toBe('—');
        expect(formatMetric({ ...cell, plan: '9999999999999999.99' }, 'MONEY', 'plan')).toBe('10 000 000 000 000 000');
    });
    it('выводит проценты в подколонках квартала, но не месяца', () => {
        expect(tableMetrics('all', 'columns', 'quarter')).toEqual(['plan', 'fact', 'diff', 'percent']);
        expect(tableMetrics('all', 'columns', 'month')).toEqual(['plan', 'fact', 'diff']);
        expect(tableMetrics('percent', 'rows', 'month')).toEqual(['percent']);
    });
    it('показывает только закрытую часть периода в заголовке', () => {
        expect(periodLabel({ key: '2027-Q1', kind: 'quarter', state: 'partial', months: ['2027-01', '2027-02'] })).toBe(
            '1 кв. (янв–фев)',
        );
        expect(totalLabel(['2027-01', '2027-02'])).toBe('Итого (янв–фев)');
    });
    it('дочерние проекты входят в выбор родителя, все сворачиваются в отсутствие фильтра', () => {
        const selected = selectionRows(options, new Set(['parent']));
        expect(selected.map((r) => [r.checked, r.implied])).toEqual([
            [true, false],
            [true, true],
            [false, false],
        ]);
        expect(selectedQuery(selected)).toEqual(['parent']);
        expect(selectedQuery(selectionRows(options, new Set(['parent', 'other'])))).toEqual([]);
        expect(selectionRows(options, new Set()).every((r) => !r.checked)).toBe(true);
    });
});

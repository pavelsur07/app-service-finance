import { describe, expect, it } from 'vitest';
import type { Plan, PlanRow } from './import.api';
import { bulkDone, isMarked, mark, marksOf, startSelection, withPage } from './selection';

const row = (id: string, selected: boolean, action: PlanRow['action'] = 'update_description'): PlanRow => ({ row_id: id, selected, action }) as PlanRow;
const plan = (id: string, items: PlanRow[], count = 0): Plan => ({ plan_id: id, items, selected_count: count }) as Plan;

describe('выбор обновлений', () => {
    it('без отметок отдаёт выбор сервера и только строки с флажками', () => {
        const state = startSelection(plan('p', [row('r2', true), row('r3', false), row('r4', false, 'create')], 1));
        expect(marksOf(state)).toEqual({ plan_id: 'p', visible: ['r2', 'r3'], selected: ['r2'] });
    });

    it('снятая отметка побеждает устаревший ответ сервера и уходит с другой страницы', () => {
        const unmarked = mark(startSelection(plan('p', [row('r2', true)], 1)), 'r2', false);
        const stale = withPage(unmarked, plan('p', [row('r2', true)], 1));
        expect(isMarked(stale, 'r2')).toBe(false);
        const next = withPage(stale, plan('p', [row('r60', true)], 2));
        expect(marksOf(next)).toEqual({ plan_id: 'p', visible: ['r60', 'r2'], selected: ['r60'] });
        expect(next.count).toBe(2);
    });

    it('другой план начинает выбор заново', () => {
        const state = withPage(mark(startSelection(plan('p', [row('r2', false)])), 'r2', true), plan('q', [row('r2', false)]));
        expect(marksOf(state)).toEqual({ plan_id: 'q', visible: ['r2'], selected: [] });
    });

    it('массовое действие держит блокировку до обновлённой страницы', () => {
        const before = plan('p', [row('r2', true)], 1);
        const sending = { ...mark(startSelection(before), 'r2', true), bulk: 'sending' as const };
        const early = withPage(sending, plan('p', [row('r2', true)], 1));
        expect(early.bulk).toBe('sending');
        const waiting = bulkDone(early);
        expect(waiting.bulk).toBe('reloading');
        const fresh = withPage(waiting, plan('p', [row('r2', false)], 0));
        expect(fresh.bulk).toBeNull();
        expect(marksOf(fresh).selected).toEqual([]);
    });

    it('та же страница не меняет состояние', () => {
        const page = plan('p', [row('r2', false)]);
        const state = mark(startSelection(page), 'r2', true);
        expect(withPage(state, page)).toBe(state);
    });
});

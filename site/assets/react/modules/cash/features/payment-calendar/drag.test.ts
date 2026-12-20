import { describe, it, expect } from 'vitest';
import { canDrag, dropDate, offsetLabel, needsConfirmation } from './drag';
describe('Горизонтальный перенос', () => {
    it('разрешает только один открытый платёж при наличии прав', () => {
        const plan = { status: 'PLANNED' as const, frozen: false, matched: false };
        expect(canDrag(plan, true)).toBe(true);
        expect(canDrag(plan, false)).toBe(false);
        expect(canDrag({ ...plan, status: 'PAID' }, true)).toBe(false);
        expect(canDrag({ ...plan, matched: true }, true)).toBe(false);
        expect(canDrag({ ...plan, frozen: true }, true)).toBe(false);
    });
    it('сохраняет день недели и не переносит назад в прошлое', () => {
        expect(dropDate('2026-12-30', '2027-01-04', true, '2026-12-29')).toBe('2027-01-06');
        expect(dropDate('2026-12-30', '2026-12-28', true, '2026-12-29')).toBeNull();
        expect(dropDate('2026-12-30', '2026-12-28', false, '2026-12-29')).toBeNull();
        expect(dropDate('2026-12-27', '2026-12-29', false, '2026-12-29')).toBe('2026-12-29');
        expect(offsetLabel('2028-03-01', '2028-02-28')).toBe('−2 дня');
    });
    it('требует подтверждения локального дефицита и неполной оценки', () => {
        expect(needsConfirmation([], [])).toBe(false);
        expect(needsConfirmation([null, { amount: '-10.00', date: '2027-01-03' }], [])).toBe(true);
        expect(needsConfirmation([], ['BTC'])).toBe(true);
    });
});

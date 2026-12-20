import { describe, expect, it } from 'vitest';
import { columns, settings, serialize, mark, sum } from './calendar';

describe('Платёжный календарь', () => {
    it('восстанавливает фильтры и переход месяца из URL без параметров списка', () => {
        const view = settings('?rows=accounts&hidePaid=1&onlyMoved=1&type=INFLOW&accounts[]=a', '2026-10-21');
        const days = columns(view);
        expect(days).toHaveLength(14);
        expect(days[0].from).toBe('2026-10-19');
        expect(days[13].to).toBe('2026-11-01');
        expect(settings(serialize(view), '2027-01-01')).toEqual(view);
        expect(serialize(view)).not.toContain('from=');
    });
    it('начинает восемь недель с понедельника', () => {
        const weeks = columns(settings('?scale=week&start=2026-10-21', '2026-10-21'));
        expect(weeks).toHaveLength(8);
        expect(weeks[0]).toEqual({ from: '2026-10-19', to: '2026-10-25' });
        expect(weeks[7].to).toBe('2026-12-13');
    });
    it('даёт приоритет просрочке и суммирует без потери копеек', () => {
        expect(mark(true, false, true)).toBe('over');
        expect(mark(false, true, true)).toBe('paid');
        expect(sum(['999999999999999.99', '0.02'])).toBe('1000000000000000.01');
    });
});

import { creationKey, paymentNotice } from './changes';
it('создаёт ключ UUIDv7 и объясняет, когда изменится остаток', () => {
    expect(creationKey()).toMatch(/^[a-f0-9]{8}-[a-f0-9]{4}-7[a-f0-9]{3}-[89ab][0-9a-f]{3}-[a-f0-9]{12}$/);
    expect(paymentNotice('pay')).toBe('Отмечено оплаченным. Остаток изменится, когда появится операция по счёту.');
});

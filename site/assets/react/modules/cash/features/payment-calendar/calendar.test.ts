import { describe, expect, it } from 'vitest';
import { columns, settings, serialize, mark, state, sum, visible } from './calendar';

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
    it('открывает закладки прежнего списка с их периодом, счётом и статусом', () => {
        const view = settings('?view=list&from=2026-09-01&to=2026-09-30&account_id=a&status=APPROVED', '2026-10-21');
        expect(view).toMatchObject({
            start: '2026-09-01',
            accounts: ['a'],
            status: 'APPROVED',
        });
        expect(settings(serialize(view), '2027-01-01')).toEqual(view);
        expect(settings('?status=CANCELED', '2026-10-21').status).toBe('all');
        expect(settings('?status=PAID&hidePaid=1', '2026-10-21').hidePaid).toBe(false);
    });
    it('ищет по контрагенту, статье и комментарию и отбирает по статусу', () => {
        const plan = {
            day: '2026-10-21',
            type: 'OUTFLOW',
            status: 'PLANNED',
            party: 'ООО «Полёт»',
            comment: null,
        };
        const plans = [
            { ...plan, id: 'a', article: 'Аренда' },
            { ...plan, id: 'b', article: 'Связь', status: 'APPROVED' },
        ] as Plan[];
        const found = (query: string) =>
            visible(plans, settings(query, '2026-10-21'), {
                from: '2026-10-21',
                to: '2026-10-21',
            }).map((p) => p.id);
        expect(found('')).toEqual(['a', 'b']);
        expect(found('?text=полет+аренда')).toEqual(['a']);
        expect(found('?status=APPROVED')).toEqual(['b']);
        expect(found('?text=налог')).toEqual([]);
    });
    it('не прячет согласование за просрочкой', () => {
        const plan = { date: '2026-10-20', type: 'OUTFLOW', status: 'APPROVED' } as Plan;
        expect(state(plan, '2026-10-21')).toBe('Просрочено · Согласовано');
        expect(state(plan, '2026-10-20')).toBe('Согласовано');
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

import { creationKey } from '@/react/shared/lib/creationKey';
import { paymentNotice } from './changes';
it('создаёт ключ UUIDv7 и объясняет, когда изменится остаток', () => {
    expect(creationKey()).toMatch(/^[a-f0-9]{8}-[a-f0-9]{4}-7[a-f0-9]{3}-[89ab][0-9a-f]{3}-[a-f0-9]{12}$/);
    expect(paymentNotice('pay')).toBe('Отмечено оплаченным. Остаток изменится, когда появится операция по счёту.');
});

import { money, equivalent, groups, compact } from './calendar';
import type { Plan } from './calendar';
it('сохраняет валюту в URL и по умолчанию открывает общий прогноз', () => {
    expect(settings('', '2026-10-21').currency).toBe('ALL');
    expect(serialize(settings('?currency=USD', '2026-10-21'))).toContain('currency=USD');
    expect(money('10.00', 'USD')).toContain('USD');
    expect(compact('0.01')).toBe('0,01');
});
it('округляет эквивалент до копейки и не заменяет неизвестный курс', () => {
    expect(equivalent('0.01', '90.50000000')).toBe('0.91');
    expect(equivalent('999999999999.99', '90')).toBe('89999999999999.10');
    expect(equivalent('1.23', null)).toBeNull();
});
it('группирует только платежи одной валюты', () => {
    const sample = ['RUB', 'USD', 'USD'].map(
        (currency) => ({ currency, day: '2026-10-21', type: 'OUTFLOW', status: 'PLANNED' }) as Plan,
    );
    expect(groups(sample).map((g) => g.length)).toEqual([1, 2]);
});

import { previewMessage } from './changes';
it('предупреждает о минусе счёта при положительном общем остатке', () => {
    expect(previewMessage({ wasGap: false, partial: false, currencyGap: false, accountGap: true })).toBe(
        'Не хватит денег на отдельном счёте',
    );
    expect(previewMessage({ wasGap: true, partial: false, currencyGap: false, accountGap: true })).not.toBe(
        'Разрыв закроется',
    );
});

import { gapCandidates } from './calendar';
it('сортирует помощь при разрыве по эквиваленту и исключает поступления без курса', () => {
    const plans = [
        { currency: 'KZT', amount: '500000.00' },
        { currency: 'USD', amount: '10000.00' },
        { currency: 'BTC', amount: '1.00', type: 'INFLOW' },
    ] as Plan[];
    expect(
        gapCandidates({
            plans,
            currency: 'ALL',
            excluded: ['BTC'],
            rates: { KZT: { rate: '0.17', date: null }, USD: { rate: '90', date: null } },
        }).map((p) => p.currency),
    ).toEqual(['USD', 'KZT']);
});

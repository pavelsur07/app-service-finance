import { describe, expect, it } from 'vitest';
import { manualEffect, presetGroups, startMonths, transferStatus, visibleAccruals } from './accrualModel';
import type { AccrualRule, CashAccount } from './cash.types';

const rule = (key: string, name: string, accountId: string | null = null): AccrualRule => ({ key, kind: 'category', name, accountId, suggested: null });
const account: CashAccount = { id: 'a1', name: 'Расчёты по зарплате', article: '', articlePath: [], code: 'ACC_PAYROLL', side: 'passive', use: 'counter', marketplace: false };
const rules = [rule('k1', 'Оплата труда', 'a1'), rule('k2', 'Аренда'), rule('k3', 'Налог на прибыль')];
const keys = (...args: Parameters<typeof visibleAccruals>): string[] => visibleAccruals(...args).map(({ key }) => key);

describe('начисления', () => {
    it('отбирает строки без счёта и ищет по статье и счёту', () => {
        expect(keys(rules, [account], {}, 'none', '')).toEqual(['k2', 'k3']);
        expect(keys(rules, [account], {}, 'all', 'РАСЧЕТЫ')).toEqual(['k1']);
    });

    it('изменённая строка видна при любом отборе', () => {
        expect(keys(rules, [account], { k2: { from: null, to: 'a1' } }, 'none', 'налог')).toEqual(['k2', 'k3']);
    });

    it('предлагает прежний месяц начала, иначе текущий', () => {
        expect(startMonths({ bookStart: '2026-08-10', start: null }, '2027-01-01')).toEqual({ min: '2026-08', max: '2027-01', value: '2027-01' });
        expect(startMonths({ bookStart: '2026-08-10', start: '2026-10-01' }, '2027-01-01').value).toBe('2026-10');
    });

    it('проводка удалённого документа видна, даже когда документов не осталось', () => {
        expect(transferStatus({ total: 0, missing: 1, matched: false, manual: 0 })).toBe('Требуют проведения или отмены: 1. Документов ОПиУ за период: 0');
        expect(transferStatus({ total: 0, missing: 0, matched: true, manual: 0 })).toBe('Документов ОПиУ за период нет');
        expect(transferStatus({ total: 2, missing: 0, matched: true, manual: 0 })).toBe('Все документы ОПиУ начислены: 2');
        expect(transferStatus({ total: 2, missing: 0, matched: true, manual: 1 })).toBe('Сервис начислил всё, что может. Провести вручную: 1 из 2');
    });

    it('не выдаёт неполную сумму ручных документов за полную', () => {
        expect(manualEffect('−100 ₽', 2, 0)).toBe(' Влияние на прибыль: −100 ₽.');
        expect(manualEffect('−100 ₽', 2, 1)).toBe(' Влияние на прибыль: −100 ₽. Сумма известна не полностью, документов: 1.');
        expect(manualEffect('0 ₽', 1, 1)).toBe(' Сумма известна не полностью, документов: 1.');
    });

    it('ставит оплату и начисление одного счёта рядом', () => {
        const line = (key: string, accountId: string) => ({ key, accountId, title: key, hint: false });
        const groups = presetGroups([line('money:1', 'create'), line('money:2', 'create'), line('category:out:1', 'a1'), line('category:out:2', 'a2'), line('accrual:category:1', 'a1')]);
        expect(groups.map((group) => group.map(({ key }) => key))).toEqual([['money:1'], ['money:2'], ['category:out:1', 'accrual:category:1'], ['category:out:2']]);
    });
});

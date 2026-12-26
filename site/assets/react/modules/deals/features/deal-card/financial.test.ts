import { describe, expect, it } from 'vitest';
import { financialBody, reversalDates } from './financial';

describe('Управленческий учёт', () => {
    it('различает отсутствие вычета и подтверждённый ноль', () => {
        expect(financialBody([['inputVat', '3 000,00'], ['deductibleVat', '0'], ['centerId', '']])).toEqual({ inputVat: '3000.00', deductibleVat: '0', centerId: null });
    });
    it('сохраняет номер документа и не переводит сумму во float', () => {
        expect(financialBody([['number', '15 А'], ['gross', '111 222,33']])).toEqual({ number: '15 А', gross: '111222.33' });
    });
    it('показывает дату снятия долга отдельно от отмены дохода', () => {
        expect(reversalDates('2026-02-28', '2026-03-05')).toContain('28.02.2026');
        expect(reversalDates('2026-02-28', '2026-03-05')).toContain('05.03.2026');
    });
});

it('различает аванс, полную оплату и переплату до копейки', async () => {
    const { paidLabel } = await import('./financial');
    expect(paidLabel('0.00', '10.00')).toBe('Не оплачено');
    expect(paidLabel('1.00', '10.00')).toBe('Частично');
    expect(paidLabel('10.00', '10.00')).toBe('Оплачено');
    expect(paidLabel('10.01', '10.00')).toBe('Переплата');
});

it('отправляет копейки распределения и разбивку по типам', () => {
    expect(financialBody([['amount', '1 234,01'], ['expenseCategory.a', 'x'], ['expenseCategory.b', 'y']]))
        .toEqual({ amount: '1234.01', expenseCategories: { a: 'x', b: 'y' } });
});

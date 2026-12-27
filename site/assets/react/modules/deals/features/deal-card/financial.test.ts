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

it('при частичной реализации передаёт только выбранные строки и сохраняет явный ноль расходов', () => {
    expect(financialBody([['quantities.a','3,25'], ['quantities.b',''], ['lineAmounts.c','10 000,10'], ['costAmounts.d','0'], ['costItems.e','a']]))
        .toEqual({ quantities: { a: '3.25' }, lineAmounts: { c: '10000.10' }, costAmounts: { d: '0' }, costItems: { e: 'a' } });
});

it('не включает нераспределённую часть в оплату договора', async () => {
    const { paidLabel } = await import('./financial');
    expect(paidLabel('100.00','100.00','60.00')).toBe('Частично');
});

it('считает остатки по строке без отменённых актов и без потери копеек', async () => {
    const { lineRemainder } = await import('./financial');
    const lines = { x: { qty: '0.333333333333', gross: '10.01', vat: '0.00' } };
    expect(lineRemainder({ id: 'x', qty: '1.00', amount: '30.03' }, [lines])).toEqual({ qty: '0.666666666667', amount: '20.02' });
});

it('показывает только действующие признания распределённого расхода', async () => {
    const { costRecognition } = await import('./financial');
    const share = { sources: { a: { amount: '10.02', item: null } } };
    expect(costRecognition('a', [
        { number: '1', recognized_at: '2026-02-01', cancelled_at: null, breakdown: share },
        { number: '2', recognized_at: '2026-03-01', cancelled_at: '2026-03-10', breakdown: share },
    ])).toEqual([{ number: '1', date: '2026-02-01', amount: '10.02' }]);
});

it('показывает остаток расхода после частичных актов', async () => {
    const { amountRemainder } = await import('./financial');
    expect(amountRemainder('100.01', ['40.02', '10.00'])).toBe('49.99');
});

describe('Распределение поступления', () => {
    it('отправляет только выбранные суммы актов и авансов', () => {
        expect(financialBody([['saleAmounts.a', '60 000,01'], ['saleAmounts.b', ''], ['advances.d', '24 400']]))
            .toEqual({ saleAmounts: { a: '60000.01' }, advances: { d: '24400' } });
    });

    it('оставляет свободную часть покупателю до копейки', async () => {
        const { paymentBalance } = await import('./financial');
        expect(paymentBalance('100000.00', { 'saleAmounts.a': '60 000,01', 'advances.b': '24400' }, { a: '62000.00' }))
            .toEqual({ total: '84400.01', left: '15599.99', error: '' });
    });

    it('блокирует пустой выбор, переплату и превышение долга', async () => {
        const { paymentBalance } = await import('./financial');
        expect(paymentBalance('10.00', {}, {}).error).toBeTruthy();
        expect(paymentBalance('10.00', { 'advances.d': '10.01' }, {}).error).toBeTruthy();
        expect(paymentBalance('10.00', { 'saleAmounts.a': '1.01' }, { a: '1.00' }).error).toBeTruthy();
        expect(paymentBalance('10.00', { 'advances.d': '1.001' }, {}).error).toBeTruthy();
        expect(paymentBalance('10.00', { 'advances.d': '0' }, {}).error).toBeTruthy();
    });
});

it('отправляет направление корректировки и разницу по выбранной позиции', () => {
    expect(financialBody([['increase', 'false'], ['lineAmounts.x', '1 200,50'], ['lineAmounts.y', '']]))
        .toEqual({ increase: false, lineAmounts: { x: '1200.50' } });
    expect(financialBody([['increase','true']])).toEqual({increase:true});
});

it('сверяет оплату с изменённой суммой и выделяет долг перед покупателем', async () => {
    const { paidLabel } = await import('./financial');
    expect(paidLabel('73.20','122.00','0.00','-48.80','0.00')).toBe('Оплачено');
    expect(paidLabel('97.60','122.00','0.00','-48.80','24.40')).toBe('К возврату');
    expect(paidLabel('0.00','122.00','0.00','-122.00','0.00')).toBe('Расчёты закрыты');
});

it('передаёт только изменённые условия и сверяет прежнюю стоимость остатка', async () => {
    const { amendmentBody } = await import('./financial');
    const body = amendmentBody([
        ['number', 'ДС-2'], ['changes.comment', ''], ['changes.paymentTerms', 'Аванс'],
        ['remainingAmounts.x', '1 220,50'], ['remainingAmounts.y', ''],
    ], { comment: 'Срочно', paymentTerms: 'Аванс' }, { x: '122.00', y: '50.00' });
    expect(body).toEqual({ number: 'ДС-2', changes: { comment: '' }, remainingAmounts: { x: '1220.50' }, expectedRemaining: { x: '122.00' } });
});

it('не включает нераспределённую оплату и сумму к возврату по акту в избыток аванса', async () => {
    const { excessAdvance } = await import('./financial');
    expect(excessAdvance({ received: '210.12', unallocated: '60.00', refund_due: '10.00', gross: '150.00', adjustment: '-10.00' })).toBe('0.12');
});

it('сохраняет пробелы и переносы строк нетронутых условий договора', async () => {
    const { amendmentBody } = await import('./financial');
    expect(amendmentBody([['changes.paymentTerms', ' Аванс\nОстаток ']], { paymentTerms: ' Аванс\r\nОстаток ' }, {})).toEqual({});
});

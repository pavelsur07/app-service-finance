import { describe, expect, it } from 'vitest';
import { choiceLabel, choiceNote, decisionLabel } from './refundPl';

const document = { id: 'd', date: '2026-07-18', amount: '1000.00' };
const plan = (source: boolean, reversal: boolean, direction: 'INFLOW' | 'OUTFLOW' = 'OUTFLOW') => ({
    direction,
    original: { id: 'o', occurred_at: '2026-07-18', amount: '1000.00', document: source ? document : null },
    refund: { id: 'r', occurred_at: '2026-07-19', amount: '1000.00', document: reversal ? document : null },
});

describe('возврат в ОПиУ', () => {
    it.each([[false, false, 'Создать расход и сторно'], [false, true, 'Создать расход и связать со сторно'], [true, false, 'Сторнировать'], [true, true, 'Связать документы']])('сторно: оплата %s, возврат %s', (source, reversal, label) => {
        expect(choiceLabel(plan(source, reversal), 'reverse')).toBe(label);
    });

    it('без сторно и решение — по направлению оплаты', () => {
        expect(choiceLabel(plan(true, false), 'keep')).toBe('Сохранить расход без сторно');
        expect(choiceLabel(plan(false, false, 'INFLOW'), 'keep')).toBe('Создать доход без сторно');
        expect(decisionLabel(plan(false, false, 'INFLOW'), 'keep')).toBe('Сохранён доход');
    });

    it('пояснение о повторных проводках — только когда оба документа есть', () => {
        expect(choiceNote(plan(true, true), 'reverse')).toContain('Повторных проводок не будет');
        expect(choiceNote(plan(true, false), 'reverse')).toBeNull();
    });
});

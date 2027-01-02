import { it, expect } from 'vitest';
import { changeType, totals, changes, validate, initial, emptyCharge } from './form';
it('складывает в копейках, уменьшает расход только на вычет', () => {
    const row = { ...emptyCharge('x', '2026-02-01'), amount: '10,10', inputVat: '1.01', deductibleVat: '1.00' };
    expect(totals([row, { ...row, amount: '1.20', deductibleVat: null }], '8')).toEqual({
        amount: '11.30',
        cost: '10.30',
        vat: '2.02',
        margin: '-2.30',
    });
});
it('передаёт только изменённые части и пустой массив при удалении последней строки', () => {
    const base = initial(null, null, '2026-02-01');
    expect(changes(base, base)).toEqual({});
    expect(changes({ ...base, charges: [emptyCharge('x', '2026-02-01')] }, base)).toEqual({ charges: [] });
    expect(Object.keys(changes(base, { ...base, terms: { ...base.terms, comment: 'условие' } }))).toEqual(['terms']);
});
it('ошибки относятся к UUID расхода', () => {
    const base = initial(null, null, '2026-02-01');
    const row = { ...emptyCharge('x', ''), amount: '1', inputVat: '1' };
    expect(validate({ ...base, charges: [row] }, false)).toMatchObject({
        'charges[x].chargeTypeId': expect.any(String),
        'charges[x].inputVat': expect.any(String),
        'charges[x].recognizedAt': expect.any(String),
    });
});
it('при смене типа только редактор финансов сбрасывает индивидуальную статью', () => {
    const row = { ...emptyCharge('x', ''), chargeTypeId: 'old', expenseCategoryId: 'article' };
    expect(changeType(row, 'old', true)).toEqual({ chargeTypeId: 'old', expenseCategoryId: 'article' });
    expect(changeType(row, 'new', false)).toEqual({ chargeTypeId: 'new', expenseCategoryId: 'article' });
    expect(changeType(row, 'new', true)).toEqual({ chargeTypeId: 'new', expenseCategoryId: '' });
});

import { describe, expect, it } from 'vitest';
import type { BudgetGridRow } from './budget-grid.types';
import { lostInput, mergePending, mergeRejected, planPaste, rejectedCells, settleRejected, visibleRows } from './grid-logic';

const row = (id: string, level: number, flow: BudgetGridRow['flow'] = 'income', editable = true): BudgetGridRow => ({
    id,
    code: null,
    name: id,
    level,
    type: editable ? 'LEAF_INPUT' : 'SUBTOTAL',
    flow,
    format: 'MONEY',
    editable,
    values: {},
    total: '0.00',
    comments: {},
    rule: null,
});

// Выручка ▾ (WB, Ozon), Расходы ▾ (Аренда ▾ (Склад)), Прибыль.
const ROWS = [
    row('rev', 1, 'income', false), row('wb', 2), row('ozon', 2),
    row('exp', 1, 'expense', false), row('rent', 2, 'expense', false), row('stock', 3, 'expense'),
    row('profit', 1, 'none', false),
];
const MONTHS = ['2027-01', '2027-02', '2027-03'];

describe('visibleRows', () => {
    it('без свёртки — все строки, дочерние отмечены у групп', () => {
        const result = visibleRows(ROWS, new Set());
        expect(result.map((r) => r.row.id)).toEqual(ROWS.map((r) => r.id));
        expect(result.filter((r) => r.hasChildren).map((r) => r.row.id)).toEqual(['rev', 'exp', 'rent']);
    });

    it('свёрнутая группа прячет всё поддерево до строки своего уровня', () => {
        const result = visibleRows(ROWS, new Set(['exp']));
        expect(result.map((r) => r.row.id)).toEqual(['rev', 'wb', 'ozon', 'exp', 'profit']);
        expect(result.find((r) => r.row.id === 'exp')?.collapsed).toBe(true);
    });

    it('свёртка листа без дочерних ничего не прячет', () => {
        expect(visibleRows(ROWS, new Set(['wb'])).length).toBe(ROWS.length);
    });
});

describe('planPaste', () => {
    const rows = [ROWS[1], ROWS[2], ROWS[3], ROWS[5]];
    const editable = (p: { row: number }): boolean => rows[p.row]?.editable ?? false;

    it('прямоугольник с текущей ячейки, разные записи чисел', () => {
        const plan = planPaste('1 000\t2000,5\r\n3\t4\r\n', { row: 0, col: 0 }, rows, MONTHS, editable);
        expect(plan.skipped).toBe(0);
        expect(plan.cells.map((c) => [c.row.id, c.month, c.amount])).toEqual([
            ['wb', '2027-01', '1000.00'], ['wb', '2027-02', '2000.50'],
            ['ozon', '2027-01', '3.00'], ['ozon', '2027-02', '4.00'],
        ]);
    });

    it('нередактируемые, нечисловые и пустые — пропуск со счётом; пустая не очищает', () => {
        const plan = planPaste('x\t\t5\n1\t2\t3', { row: 1, col: 0 }, rows, MONTHS, editable);
        expect(plan.cells.map((c) => [c.row.id, c.month])).toEqual([['ozon', '2027-03']]);
        expect(plan.skipped).toBe(5);
    });

    it('за декабрём и за последней строкой — отбрасывается без счёта', () => {
        const plan = planPaste('1\t2\t3\n4\n5', { row: 3, col: 1 }, rows, MONTHS, editable);
        expect(plan.cells.map((c) => [c.row.id, c.month, c.amount])).toEqual([['stock', '2027-02', '-1.00'], ['stock', '2027-03', '-2.00']]);
        expect(plan.skipped).toBe(0);
    });

    it('расход — с минусом, ввод с минусом в расходе — доход', () => {
        const plan = planPaste('-7', { row: 3, col: 0 }, rows, MONTHS, editable);
        expect(plan.cells[0]?.amount).toBe('7.00');
    });

    it('пустой буфер — ничего', () => {
        expect(planPaste('', { row: 0, col: 0 }, rows, MONTHS, editable)).toEqual({ cells: [], skipped: 0 });
    });
});

describe('rejectedCells', () => {
    const cell = (rowId: string, projectDirectionId = 'p') => ({ rowId, month: '2027-01', amount: '-5.00', comment: null, projectDirectionId, responsibilityCenterId: 'c' });
    const grid = (rows: BudgetGridRow[]) => ({ pair: { projectDirectionId: 'p', responsibilityCenterId: 'c' }, rows });

    it('отбирает статьи, которые больше нельзя править, и пропавшие', () => {
        const result = rejectedCells([cell('stock'), cell('ruled'), cell('gone')], [grid([row('stock', 1), row('ruled', 1, 'expense', false)])]);

        expect(result.map(({ rowId, name, flow }) => [rowId, name, flow])).toEqual([['ruled', 'ruled', 'expense'], ['gone', 'статья', 'none']]);
    });

    it('название пропавшей статьи берёт из прежней сетки', () => {
        const [result] = rejectedCells([cell('stock')], [grid([])], [row('stock', 1, 'expense')]);

        expect([result.name, result.flow]).toEqual(['stock', 'expense']);
    });

    it('правки пары, сетку которой не проверяли, не трогает', () => {
        expect(rejectedCells([cell('ruled', 'other')], [grid([row('ruled', 1, 'expense', false)])])).toEqual([]);
    });
});

describe('lostInput', () => {
    const pair = { projectDirectionId: 'p', responsibilityCenterId: 'c' };

    it('нечисловой ввод хранится текстом, число — суммой в знаке отчёта', () => {
        expect(lostInput(row('stock', 1, 'expense'), '2027-01', ' 12 тыс ', pair)).toMatchObject({ rowId: 'stock', name: 'stock', rawText: '12 тыс', ...pair });
        const amount = lostInput(row('stock', 1, 'expense'), '2027-01', '700', pair);
        expect(amount.amount).toBe('-700.00');
        expect(amount.rawText).toBeUndefined();
    });

    it('уходит из списка, когда в ту же ячейку записали сумму', () => {
        const lost = lostInput(row('a', 1), '2027-01', 'абв', pair);
        const saved = { rowId: 'a', month: '2027-01', amount: '5.00', comment: null, ...pair };
        expect(settleRejected([lost], [{ ...saved, projectDirectionId: 'other' }])).toEqual([lost]);
        expect(settleRejected([lost], [saved])).toEqual([]);
    });
});

describe('порядок правок одной ячейки', () => {
    const pair = { projectDirectionId: 'p', responsibilityCenterId: 'c' };
    const text = { ...lostInput(row('a', 1), '2027-01', 'абв', pair), inputOnly: true, seq: 2 };
    const sum = (seq: number) => ({ rowId: 'a', month: '2027-01', amount: '500.00', comment: null, ...pair, seq });

    it('сохранённая сумма снимает только более ранний текст', () => {
        expect(settleRejected([text], [sum(1)])).toEqual([text]);
        expect(settleRejected([text], [sum(3)])).toEqual([]);
    });

    it('отклонённая сумма заменяет только более ранний текст, комментарий не теряется', () => {
        const blocked = (seq: number) => ({ ...sum(seq), comment: 'важно', name: 'a', flow: 'income' as const });
        expect(mergeRejected([text], [blocked(1)])).toMatchObject([{ rawText: 'абв', comment: 'важно', seq: 2 }]);
        const [newer] = mergeRejected([text], [blocked(3)]);
        expect([newer.amount, newer.rawText]).toEqual(['500.00', undefined]);
    });

    it('комментарий поверх ранней суммы не делает её новее текста', () => {
        const merged = mergePending(sum(1), { ...sum(3), comment: 'важно', commentOnly: true });
        expect(settleRejected([text], [merged])).toEqual([text]);
    });

    it('с ранней суммой записали комментарий: он уходит, текст остаётся', () => {
        expect(settleRejected([{ ...text, comment: 'важно' }], [{ ...sum(1), comment: 'важно' }])).toEqual([text]);
    });

    it('комментарий ранней суммы новее унаследованного текстом', () => {
        const blocked = { ...sum(1), name: 'a', flow: 'income' as const };
        const before = { ...text, comment: 'старый' };
        expect(mergeRejected([before], [{ ...blocked, comment: 'новый' }])).toMatchObject([{ rawText: 'абв', comment: 'новый' }]);
        expect(mergeRejected([before], [{ ...blocked, commentDeleted: true }])).toMatchObject([{ rawText: 'абв', comment: null, commentDeleted: true }]);
        expect(mergeRejected([before], [blocked])).toMatchObject([{ rawText: 'абв', comment: 'старый' }]);
    });

    it('статья стала недоступной: запись больше не только про нечисловой ввод', () => {
        const comment = { ...sum(3), comment: 'важно', commentOnly: true, name: 'a', flow: 'income' as const };
        expect(mergeRejected([text], [comment])[0].inputOnly).toBeUndefined();
        expect(mergeRejected([text], [{ ...comment, commentOnly: false, seq: 1 }])[0].inputOnly).toBeUndefined();
    });
});

describe('settleRejected', () => {
    const cell = (rowId: string, comment: string | null) => ({ rowId, month: '2027-01', amount: '5.00', comment, projectDirectionId: 'p', responsibilityCenterId: 'c' });
    const lost = (rowId: string, comment: string | null) => ({ ...cell(rowId, comment), name: rowId, flow: 'income' as const });

    it('сохранённые ячейки уходят, остальные остаются', () => {
        expect(settleRejected([lost('a', null), lost('b', null)], [cell('a', null)]).map(({ rowId }) => rowId)).toEqual(['b']);
    });

    it('сохранили только сумму — комментарий остаётся в списке', () => {
        expect(settleRejected([lost('a', 'важно')], [cell('a', null)])).toEqual([{ ...lost('a', 'важно'), amountSaved: true }]);
        expect(settleRejected([lost('a', 'важно')], [cell('a', 'важно')])).toEqual([]);
    });

    it('сохранили только комментарий — несохранённая сумма остаётся в списке', () => {
        const comment = { ...cell('a', 'важно'), amount: '1.00', commentOnly: true };
        expect(settleRejected([lost('a', null)], [comment])).toEqual([lost('a', null)]);
        expect(settleRejected([lost('a', 'важно')], [comment])).toEqual([lost('a', null)]);
        expect(settleRejected([{ ...lost('a', 'важно'), amountSaved: true }], [comment])).toEqual([]);
        expect(settleRejected([lost('a', null)], [{ ...comment, amount: '5.00' }])).toEqual([]);
        expect(settleRejected([{ ...lost('a', null), rawText: 'x' }], [{ ...comment, amount: '5.00' }])).toHaveLength(1);
    });

    it('комментарий к ячейке с неотправленной суммой уходит как правка суммы', () => {
        const comment = { ...cell('a', 'важно'), commentOnly: true };
        expect(mergePending(cell('a', null), comment).commentOnly).toBe(false);
        expect(mergePending(comment, comment).commentOnly).toBe(true);
        expect(mergePending(undefined, comment).commentOnly).toBe(true);
    });

    it('отклонённый комментарий не выдаёт прежнюю сумму за правку и не стирает несохранённую', () => {
        const [comment] = rejectedCells([{ ...cell('a', 'важно'), amount: '1.00', commentOnly: true }], [{ pair: cell('a', null), rows: [] }]);
        expect(comment.amountSaved).toBe(true);
        expect(mergeRejected([], [comment])).toEqual([comment]);
        expect(mergeRejected([lost('a', null)], [comment])).toMatchObject([{ amount: '5.00', comment: 'важно' }]);
        expect(mergeRejected([lost('a', null)], [comment])[0].amountSaved).toBeUndefined();
        expect(mergeRejected([lost('a', 'важно')], [{ ...lost('a', null), amount: '7.00' }])).toMatchObject([{ amount: '7.00', comment: 'важно' }]);
    });

    it('отклонённое удаление комментария остаётся в списке, пока его не сохранят', () => {
        const erase = { ...cell('a', null), commentOnly: true, commentDeleted: true };
        const [rejected] = rejectedCells([erase], [{ pair: erase, rows: [] }]);
        expect(settleRejected([rejected], [cell('a', 'прежний')])).toHaveLength(1);
        expect(settleRejected([rejected], [cell('a', null)])).toEqual([]);
        expect(mergeRejected([lost('a', 'новый')], [rejected])).toMatchObject([{ amount: '5.00', comment: null, commentDeleted: true }]);
        expect(mergeRejected([rejected], [lost('a', null)])).toMatchObject([{ comment: null, commentDeleted: true }]);
        expect(mergeRejected([rejected], [lost('a', 'новый')])[0].commentDeleted).toBe(false);
        // Сумму ввели после удаления, до отправки: уходит одной правкой, удаление не забыто.
        expect(mergePending(erase, cell('a', null)).commentDeleted).toBe(true);
        expect(mergePending(erase, cell('a', 'новый')).commentDeleted).toBeUndefined();
    });
});

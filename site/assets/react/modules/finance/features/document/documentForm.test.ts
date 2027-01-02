import { describe, expect, it } from 'vitest';
import { ApiError } from '@/api/client';
import { formatAmount, fromKopecks, kopecks, parseAmount } from './amounts';
import { addRow, cardState, changeInherited, duplicateRow, isDirty, isOverridden, newState, patchRow, removeRow, saveFailure, summaryLines, toRequest, totalsOf, validate, withoutErrors } from './documentForm';
import type { DocumentState, Flow } from './documentForm';
import type { Card } from './document.api';

const options = { defaultDate: '2026-12-29', types: [], categories: [], projects: [], responsibilityCenters: [] };
const flows = new Map<string, Flow>([['in', 'INCOME'], ['out', 'EXPENSE'], ['sign', 'NONE']]);
const withRows = (rows: [string, string][], type = 'OTHER'): DocumentState => ({
    ...newState(options), type, rows: rows.map(([categoryId, amount], index) => ({ key: index + 1, id: `o${index}`, categoryId, amount, projectId: '', centerId: '', comment: '' })),
});

describe('сумма', () => {
    it.each([['1 250,5', '1250.5', '1\xa0250,50'], ['−12', '-12', '−12,00'], ['-0,07', '-0.07', '−0,07'], ['1,005', '1.005', '1,005']])('%s', (raw, parsed, shown) => {
        expect(parseAmount(raw)).toBe(parsed);
        expect(formatAmount(raw)).toBe(shown);
    });

    it('копейки туда и обратно', () => {
        expect(['-0.07', '10.1', '−5', 'сто'].map(kopecks)).toEqual([-7, 1010, -500, 0]);
        expect([-7, 1010, 0].map(fromKopecks)).toEqual(['-0.07', '10.10', '0.00']);
    });
});

describe('итоги', () => {
    it('обычный документ — модуль суммы, без статьи — не входит', () => {
        expect(totalsOf(withRows([['in', '100,10'], ['out', '-30,05'], ['sign', '-5'], ['sign', '2'], ['', '7'], ['', '']]), flows, null))
            .toMatchObject({ income: '102.10', expense: '35.05', result: '67.05', uncategorized: 1, sum: 7405 });
    });

    it('возврат вычитается, отрицательная сумма возвратом не бывает', () => {
        const totals = totalsOf(withRows([['out', '40'], ['out', '-10'], ['in', '100']]), flows, 'INFLOW');
        expect(totals).toMatchObject({ income: '100.00', expense: '-30.00', result: '130.00' });
        expect([...totals.rows.values()].map((row) => row.refund)).toEqual([true, false, false]);
        expect(totalsOf(withRows([['in', '100']]), flows, 'OUTFLOW').income).toBe('-100.00');
    });

    it('документ маркетплейса — со знаком, без возвратов', () => {
        expect(totalsOf(withRows([['out', '-300'], ['out', '50'], ['in', '-20']], 'marketplace_pl'), flows, 'INFLOW'))
            .toMatchObject({ income: '-20.00', expense: '250.00', result: '-270.00' });
    });
});

describe('операции и шапка', () => {
    it('новая и дубль берут значения шапки и исходной строки', () => {
        const added = addRow({ ...withRows([['in', '1']]), projectId: 'p1', centerId: 'c1' });
        expect(added.rows[1]).toMatchObject({ key: 2, id: null, projectId: 'p1', centerId: 'c1' });
        const doubled = duplicateRow(added, 1);
        expect(doubled.rows.map((row) => [row.key, row.id, row.categoryId])).toEqual([[1, 'o0', 'in'], [3, null, 'in'], [2, null, '']]);
        expect(removeRow(doubled, 1).rows.map((row) => row.key)).toEqual([3, 2]);
    });

    it('смена шапки не трогает заданное вручную', () => {
        const start = { ...withRows([['in', '1'], ['in', '2'], ['in', '3']]), projectId: 'p1' };
        const state = patchRow({ ...start, rows: start.rows.map((row) => ({ ...row, projectId: 'p1' })) }, 2, { projectId: 'own' });
        const changed = changeInherited(state, 'projectId', 'p2', 'Краснодар');
        expect(changed.state.rows.map((row) => row.projectId)).toEqual(['p2', 'own', 'p2']);
        expect(changed.note).toBe('Проект «Краснодар» подставлен в 2 из 3 операций. В 1 задан вручную.');
        expect(changed.state.rows.map((row) => isOverridden(changed.state, row, 'projectId'))).toEqual([false, true, false]);
        expect(changeInherited(changed.state, 'projectId', '', '').note).toBe('Проект очищен в 2 из 3 операций. В 1 задан вручную.');
        expect(changeInherited(newState(options), 'centerId', 'c', 'Офис').note).toBe('ЦФО «Офис» подставлен в 1 из 1 операции.');
    });
});

describe('запрос и ошибки', () => {
    it('пустое — null, сумма — с точкой', () => {
        expect(toRequest(withRows([['', '−1 250,5']]), { version: 'v' })).toEqual({
            date: '2026-12-29', number: null, type: 'OTHER', counterpartyId: null, projectDirectionId: null, responsibilityCenterId: null, description: null,
            operations: [{ id: 'o0', categoryId: null, amount: '-1250.5', projectDirectionId: null, responsibilityCenterId: null, comment: null }],
            idempotencyKey: null, sourceId: null, version: 'v',
        });
    });

    it('другая запись суммы — не правка, порядок и новая строка — правка', () => {
        const initial = withRows([['in', '100,00'], ['out', '5']]);
        expect(isDirty(patchRow(initial, 1, { amount: '100' }), initial)).toBe(false);
        expect(isDirty(patchRow(initial, 1, { amount: '100,01' }), initial)).toBe(true);
        expect(isDirty(addRow(initial), initial)).toBe(true);
    });

    it('копия — без id операций', () => {
        const card = { date: '2026-01-01', number: null, type: 'OTHER', counterparty: null, project: null, responsibilityCenter: null, description: null, operations: [{ id: 'x', category: null, project: null, responsibilityCenter: null, amount: '-5.00', comment: null }] } as unknown as Card;
        expect(cardState(card, true).rows[0]).toMatchObject({ id: null, amount: '−5,00' });
        expect(cardState(card, false).rows[0]?.id).toBe('x');
    });

    it('проверка до отправки', () => {
        expect(validate({ ...withRows([['', ''], ['', 'сто'], ['', '1,234'], ['', '-5'], ['', '0']]), date: '' })).toEqual({
            date: 'Укажите дату документа.', '1.amount': 'Введите сумму', '2.amount': 'Введите число, например 1 250,00', '3.amount': 'Введите число, например 1 250,00',
        });
    });

    it('ошибка сервера остаётся у своей строки после удаления соседней', () => {
        const state = withRows([['in', '1'], ['in', '2']]);
        const failure = saveFailure(new ApiError(422, 'validation_failed', 'Проверьте', { 'operations[1].amount': 'Введите сумму', date: 'Укажите дату', прочее: 'Другое' }), true, state.rows);
        expect(failure).toMatchObject({ message: null, conflict: null });
        expect(summaryLines(failure, state.rows).map((line) => line.text)).toEqual(['Дата документа: Укажите дату', 'Операция 2, сумма: Введите сумму', 'Другое']);
        expect(summaryLines(failure, removeRow(state, 1).rows)[1]).toEqual({ text: 'Операция 1, сумма: Введите сумму', target: 'doc-op-2-amount' });
        expect(summaryLines(failure, removeRow(state, 2).rows)).toHaveLength(2);
    });

    it('исправленное поле перестаёт быть ошибкой, остальные остаются', () => {
        const failure = { message: null, conflict: null, fields: { date: 'а', projectDirectionId: 'б', '1.amount': 'в', '2.amount': 'г' } };
        expect(Object.keys(withoutErrors(failure, 1, { amount: '5' }).fields)).toEqual(['date', 'projectDirectionId', '2.amount']);
        expect(Object.keys(withoutErrors(failure, null, { projectId: 'p' }).fields)).toEqual(['date', '1.amount', '2.amount']);
        expect(withoutErrors(failure, 1, { comment: '' })).toBe(failure);
        // Ключ последней удалённой строки достаётся новой — её ошибок быть не должно.
        expect(Object.keys(withoutErrors(failure, 2, { categoryId: '', projectId: '', centerId: '', amount: '', comment: '' }).fields)).toEqual(['date', 'projectDirectionId', '1.amount']);
    });

    it('409 и обрыв связи', () => {
        expect(saveFailure(new ApiError(409, 'document_changed', 'Изменён'), false, [])).toEqual({ message: 'Изменён', fields: {}, conflict: 'changed' });
        expect(saveFailure(new ApiError(409, 'document_already_saved', 'Уже'), true, []).conflict).toBe('saved');
        expect(saveFailure(new ApiError(0, 'network_error', 'Нет связи'), true, []).message).toContain('второй раз документ не создастся');
    });
});

it('повторное сохранение оставляет разные ссылки шапки и строки без подстановок', () => {
    const card = {
        date: '2026-01-01', type: 'OTHER', counterparty: { id: 'old-party' },
        project: { id: 'p' }, responsibilityCenter: { id: 'c' },
        operations: [{ id: 'line', category: { id: 'subtotal' }, project: { id: 'other' },
            responsibilityCenter: { id: 'archived' }, amount: '5.00' }],
    } as unknown as Card;
    expect(toRequest(cardState(card, false), { version: 'v' })).toMatchObject({
        projectDirectionId: 'p', responsibilityCenterId: 'c', counterpartyId: 'old-party',
        operations: [{ id: 'line', categoryId: 'subtotal', projectDirectionId: 'other', responsibilityCenterId: 'archived' }],
    });
});

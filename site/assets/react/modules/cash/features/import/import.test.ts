import { describe, expect, it } from 'vitest';
import { ApiError } from '@/api/client';
import { amountUnused, EMPTY_MAPPING, fitMapping, importProblem, mappingErrors, rowNumber, statementParty, uploadError } from './import';
import type { StatementRow } from './import.api';

const map = (patch: Partial<typeof EMPTY_MAPPING>) => ({ ...EMPTY_MAPPING, ...patch });

describe('колонки файла', () => {
    it('требует дату и любой источник суммы', () => {
        expect(Object.keys(mappingErrors(EMPTY_MAPPING))).toEqual(['date', 'amount']);
        expect(mappingErrors(map({ date: 'Дата', amount: 'Сумма' }))).toEqual({});
        expect(mappingErrors(map({ date: 'Дата', outflow: 'Расход' }))).toEqual({});
        expect(Object.keys(mappingErrors(map({ date: ' ', inflow: 'Приход' })))).toEqual(['date']);
    });

    it('приход или расход отменяет колонку суммы', () => {
        expect(amountUnused(map({ amount: 'Сумма' }))).toBe(false);
        expect(amountUnused(map({ amount: 'Сумма', inflow: 'Приход' }))).toBe(true);
    });

    it('убирает колонки, которых нет в файле, и называет их один раз', () => {
        const { mapping, missing } = fitMapping(map({ date: 'Дата', inflow: 'X', outflow: 'X', description: 'Y' }), ['Дата', 'Сумма']);
        expect(mapping).toEqual(map({ date: 'Дата' }));
        expect(missing).toEqual(['X', 'Y']);
    });
});

describe('строка выписки', () => {
    const row = (direction: string | null): StatementRow => ({
        date: '01.05.2026', doc_type: null, doc_number: null, direction, amount: '1.00', purpose: null, counterparty_status: null,
        payer: { name: 'Плательщик', inn: '77', account: '1' }, receiver: { name: 'Получатель', inn: null, account: '2' },
    });

    it('контрагент — противоположная сторона', () => {
        expect(statementParty(row('outflow'))).toEqual({ name: 'Получатель', account: '2' });
        expect(statementParty(row('inflow'))).toEqual({ name: 'Плательщик (77)', account: '1' });
        expect(statementParty(row(null))).toEqual({ name: 'Плательщик (77)', account: null });
    });

    it('у перевода между своими счетами показаны оба счёта', () => {
        expect(statementParty(row('self-transfer'))).toEqual({ name: 'Перевод между своими счетами', account: '1 → 2' });
    });
});

describe('отказы', () => {
    it('ведут на нужный шаг', () => {
        const problem = (code: string) => importProblem(new ApiError(409, code, 'текст'), '/upload')?.action;
        expect(problem('cash_import_lost')).toEqual({ label: 'Загрузить файл', href: '/upload' });
        expect(problem('cash_import_mapping_required')).toEqual({ label: 'Выбрать колонки', href: '/cash/import/file/mapping' });
        expect(problem('cash_import_changed')).toBe('reload');
        expect(problem('domain_rule_violated')).toBeUndefined();
        expect(importProblem(new Error('x'), '/upload')).toBeNull();
    });

    it('загрузка объясняет размер и обрыв связи', () => {
        expect(uploadError(new ApiError(413, 'http_error', 'Ошибка сервера (413).'))).toBe('Файл слишком большой.');
        expect(uploadError(new ApiError(0, 'network_error', 'x'))).toBe('Нет связи с сервером. Повторите загрузку.');
        expect(uploadError(new ApiError(422, 'cash_import_file_invalid', 'Причина'))).toBe('Причина');
    });

    it('номер строки файла — без служебной буквы', () => {
        expect(rowNumber('r12')).toBe('12');
    });
});

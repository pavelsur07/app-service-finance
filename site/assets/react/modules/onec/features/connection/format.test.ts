import { describe, expect, it } from 'vitest';
import type { BankAccount, MoneyAccount, Package } from './connection.types';
import { currentChoice, dateTimeRu, errorsText, linkNotice, linkOptions, overlapText, packageOutcome, skippedText, startHint, suggestedStart } from './format';

const bank = (patch: Partial<BankAccount> = {}): BankAccount => ({
    id: 'b', number: '40702', bank_name: 'Банк', currency: 'RUB', present: true, money_account_id: null, import_from: null, ...patch,
});
const accounts: MoneyAccount[] = [
    { id: 'm1', name: 'Расчётный', currency: 'RUB', number: '40702', last_operation_date: '2026-12-31' },
    { id: 'm2', name: 'Касса', currency: 'RUB', number: null, last_operation_date: null },
    { id: 'm3', name: 'Долларовый', currency: 'USD', number: '1', last_operation_date: null },
];

describe('dateTimeRu', () => {
    it('показывает время сервера', () => {
        expect(dateTimeRu('2026-12-26T09:43:00+03:00')).toBe('26.12.2026 09:43');
        expect(dateTimeRu(null)).toBe('—');
    });
});

describe('linkOptions', () => {
    it('предлагает счета той же валюты и отмечает совпавший номер', () => {
        expect(linkOptions(bank(), accounts)).toEqual([
            { id: 'm1', label: 'Расчётный', hint: '•••• 0702 · RUB · номер совпадает' },
            { id: 'm2', label: 'Касса', hint: 'RUB' },
            { id: 'm3', label: 'Долларовый', hint: '•••• 1 · USD', disabledReason: 'Нужна валюта RUB' },
        ]);
    });

    it('сохраняет недоступный привязанный счёт', () => {
        expect(linkOptions(bank({ money_account_id: 'gone' }), accounts)[0]).toEqual({ id: 'gone', label: 'Привязанный счёт недоступен', disabled: true });
    });

    it('исчезнувшему из 1С счёту оставляет только текущую привязку', () => {
        expect(linkOptions(bank({ present: false, money_account_id: 'm2' }), accounts)).toEqual([{ id: 'm2', label: 'Касса', hint: 'RUB' }]);
        expect(linkOptions(bank({ present: false }), accounts)).toEqual([]);
    });
});

describe('currentChoice', () => {
    it('возвращает к привязке, если после отказа счёт пропал из списка', () => {
        const linked = bank({ money_account_id: 'm1' });
        expect(currentChoice('m2', 'm1', linkOptions(linked, accounts))).toBe('m2');
        expect(currentChoice('m3', 'm1', linkOptions(linked, accounts))).toBe('m1');
        expect(currentChoice('m3', 'm3', linkOptions(bank({ money_account_id: 'm3' }), accounts))).toBe('m3');
        expect(currentChoice('m2', 'm1', linkOptions(linked, accounts.slice(0, 1)))).toBe('m1');
        expect(currentChoice('m2', '', linkOptions(bank(), accounts.slice(0, 1)))).toBe('');
        expect(currentChoice('', 'm1', linkOptions(linked, accounts))).toBe('');
    });
});

describe('дата начала загрузки', () => {
    it('предлагает день после последней операции не из 1С', () => {
        expect(suggestedStart(accounts[0])).toBe('2027-01-01');
        expect(suggestedStart(accounts[1])).toBe('');
        expect(suggestedStart(undefined)).toBe('');
    });

    it('предупреждает о пересечении', () => {
        expect(overlapText('2027-01-01', accounts[0])).toBeNull();
        expect(overlapText('2026-12-31', accounts[0])).toBe('На счёте есть операции до 31.12.2026 не из 1С. Выписка с этой даты может их задвоить.');
        expect(overlapText('', accounts[0])).toBe('На счёте есть операции до 31.12.2026 не из 1С. Укажите дату начала загрузки.');
        expect(overlapText('', accounts[1])).toBeNull();
    });

    it('просит проверить полноту истории', () => {
        expect(startHint('', accounts[1])).toBe('Загружаются все операции 1С. Укажите дату, чтобы не загружать более ранние.');
        expect(startHint('2027-01-01', accounts[1])).toBe('Операции 1С раньше этой даты не загружаются.');
        expect(startHint('2027-01-01', accounts[0])).toBe('Операции 1С раньше этой даты не загружаются. Последняя операция не из 1С — 31.12.2026. Проверьте, что до даты начала история полная.');
    });

    it('различает привязку, смену даты и снятие', () => {
        expect(linkNotice('1', null, 'm1')).toBe('Счёт 1 привязан.');
        expect(linkNotice('1', 'm1', 'm1')).toBe('Счёт 1: дата начала загрузки сохранена.');
        expect(linkNotice('1', 'm1', null)).toBe('Привязка счёта 1 снята.');
    });

    it('называет пропущенные до даты', () => {
        expect(skippedText(4, 2)).toBe('пропущено 4, из них до даты начала 2');
        expect(skippedText(4, 0)).toBe('пропущено 4');
    });
});

describe('errorsText', () => {
    it('выделяет закрытый период', () => {
        expect(errorsText(7, 2)).toBe('Ошибок 7, из них в закрытом периоде 2');
        expect(errorsText(0, 0)).toBe('Ошибок 0');
    });
});

describe('packageOutcome', () => {
    const result = { applied: 3, cancelled: 1, created: 5, duplicates: 2, skipped: 4, unlinked: 6, errors: 7, closed_period: 2, before_start: 0 };
    const item = (patch: Partial<Package>): Package => ({
        package_id: 'p', kind: 'invoices', period_from: '2026-11-01', period_to: '2026-11-30', parts_total: 2, parts_received: 1,
        state: 'processed', error: null, result, warnings: [], parts: [], ...patch,
    });

    it('считает счета и выписки по-разному', () => {
        expect(packageOutcome(item({}))).toEqual({ text: 'Загружено 3, отменено 1', failed: false, errors: 7 });
        expect(packageOutcome(item({ kind: 'bank_statements' })).text).toBe('Создано 5, повторов 2, пропущено 4, без привязки 6');
    });

    it('называет сбой и ожидание', () => {
        expect(packageOutcome(item({ state: 'failed', error: 'Сбой.', result: null }))).toEqual({ text: 'Сбой.', failed: true, errors: null });
        expect(packageOutcome(item({ state: 'receiving', result: null })).text).toBe('Ждём остальные части');
        expect(packageOutcome(item({ state: 'pending', result: null })).text).toBe('Результата обработки пока нет');
    });
});

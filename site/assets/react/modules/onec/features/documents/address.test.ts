import { describe, expect, it } from 'vitest';
import { connectionHref, FIRST_PAGE, invoiceUrl, invoicesUrl, operationsHref, readState, statusLabel, toSearch, withFilter } from './address';

describe('адрес «Документов 1С»', () => {
    it('читает ссылки прежней страницы', () => {
        expect(readState('?id=c1&status=paid&page=2&cancelled=1&organization=o1&invoice=i1')).toEqual({
            tab: 'invoices', status: 'paid', cancelled: true, page: 2, invoice: { organization: 'o1', id: 'i1' },
        });
        expect(readState('?id=c1&status=&page=1&cancelled=')).toEqual(FIRST_PAGE);
    });

    it('неверные значения заменяет значениями по умолчанию', () => {
        expect(readState('?status=bogus&page=-3&tab=other')).toEqual(FIRST_PAGE);
        expect(readState('?page=abc')).toEqual(FIRST_PAGE);
        expect(readState('?page=99999999').page).toBe(1_000_000);
    });

    it('у выписок нет фильтров счетов', () => {
        expect(readState('?tab=statements&status=paid&page=2')).toEqual({ ...FIRST_PAGE, tab: 'statements' });
        expect(toSearch({ ...FIRST_PAGE, tab: 'statements', status: 'paid', page: 2 })).toBe('?tab=statements');
    });

    it('адрес и состояние обратимы, умолчания не пишутся', () => {
        expect(toSearch(FIRST_PAGE)).toBe('');
        const state = { ...FIRST_PAGE, status: 'not_paid' as const, cancelled: true, page: 3, invoice: { organization: 'o1', id: 'i1' } };
        expect(readState(toSearch(state))).toEqual(state);
    });

    it('новый отбор начинается с первой страницы', () => {
        expect(withFilter({ ...FIRST_PAGE, page: 4, cancelled: true }, { status: 'paid' })).toEqual({ ...FIRST_PAGE, cancelled: true, status: 'paid' });
        expect(statusLabel('partially_paid')).toBe('оплачен частично');
    });

    it('список запрашивается без открытого счёта', () => {
        expect(invoicesUrl('c1', { ...FIRST_PAGE, page: 2, invoice: { organization: 'o1', id: 'i1' } })).toBe('/api/onec/connections/c1/invoices?page=2');
        expect(invoiceUrl('c1', { organization: '../x', id: 'i1' })).toBe('/api/onec/connections/c1/invoices/..%2Fx/i1');
    });

    it('ссылки на другое подключение и операции ДДС', () => {
        expect(connectionHref('c2', 'invoices')).toBe('/onec/documents?connection=c2');
        expect(connectionHref('c2', 'statements')).toBe('/onec/documents?connection=c2&tab=statements');
        expect(operationsHref('m1', '2026-11-01', '2026-11-30')).toBe('/finance/cash-transactions/?accountId=m1&importSource=onec&dateFrom=2026-11-01&dateTo=2026-11-30');
    });
});

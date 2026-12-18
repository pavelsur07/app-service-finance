import { describe, expect, it } from 'vitest';
import { formatNumber, formatPercent, periodText } from './format';
import { qs, ROUTES } from './routes';

const NBSP = String.fromCharCode(160);

describe('format', () => {
    it('числа и проценты как vf_number', () => {
        expect(formatNumber(1234)).toBe(`1${NBSP}234`);
        expect(formatPercent(95.83)).toBe('95,8 %');
        expect(formatPercent('12.50')).toBe('12,5 %');
        expect(formatPercent(0)).toBe('0,0 %');
        expect(formatPercent(null)).toBe('—');
    });

    it('период по-русски', () => {
        expect(periodText('2026-12-01', '2026-12-18')).toBe('01.12.2026 — 18.12.2026');
    });
});

describe('routes', () => {
    it('пустые параметры не пишутся', () => {
        expect(qs({ from: '2026-12-01', to: '', status: null, page: 2 })).toBe('?from=2026-12-01&page=2');
        expect(qs()).toBe('');
    });

    it('адреса страниц прежние', () => {
        expect(ROUTES.index({ status: 'all' })).toBe('/cash-transaction-auto-rules/?status=all');
        expect(ROUTES.quality('r1', 2, 'assigned', { from: '2026-12-01' })).toBe('/cash-transaction-auto-rules/r1/quality/2/assigned?from=2026-12-01');
        expect(ROUTES.candidates({ search: 't1' }, '#phrase-review')).toBe('/cash-transaction-auto-rules/candidates?search=t1#phrase-review');
        expect(ROUTES.edit('r1', { exclusion: 't1' })).toBe('/cash-transaction-auto-rules/r1/edit?exclusion=t1');
    });
});

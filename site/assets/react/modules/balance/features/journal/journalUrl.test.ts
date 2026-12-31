import { describe, expect, it } from 'vitest';
import { hasFilters, NO_FILTERS, readUrl, toSearch } from './journalUrl';

const full = '?search=%E2%84%96+45&from=2026-08-01&to=2026-08-31&kind=operation&account_id=a&source=cash&author_id=b&status=draft&page=2';

describe('адрес списка документов', () => {
    it('прежние параметры читаются и пишутся без потерь', () => {
        const url = readUrl(full);
        expect(url).toEqual({ status: 'draft', page: 2, filters: { search: '№ 45', from: '2026-08-01', to: '2026-08-31', kind: 'operation', account_id: 'a', source: 'cash', author_id: 'b' } });
        expect(readUrl(toSearch(url))).toEqual(url);
    });

    it('пустые параметры прежней формы и незнакомые значения сбрасываются', () => {
        expect(readUrl('?search=&status=&kind=&page=1')).toEqual({ status: '', page: 1, filters: NO_FILTERS });
        expect(readUrl('?status=x&kind=x&source=manual&page=-3')).toEqual({ status: '', page: 1, filters: NO_FILTERS });
        expect(toSearch(readUrl(''))).toBe('');
    });

    it('неверная дата остаётся: ошибку показывает сервер', () => expect(toSearch(readUrl('?from=2026-02-30'))).toBe('?from=2026-02-30'));

    it('слишком большой номер страницы не превращается в первую', () => expect(readUrl('?page=9223372036854775807').page).toBe(Number.MAX_SAFE_INTEGER));

    it('вкладка статуса — не фильтр', () => {
        expect(hasFilters(readUrl('?status=draft').filters)).toBe(false);
        expect(hasFilters(readUrl('?source=other').filters)).toBe(true);
    });
});

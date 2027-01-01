import { describe, expect, it } from 'vitest';
import { readUrl, toSearch } from './cashUrl';

const empty = { tab: 'todo', filter: 'all', search: '', through: '', source: '' };

describe('адрес «Проводок ДДС»', () => {
    it.each([
        ['', {}],
        ['?source=a1', { source: 'a1' }],
        ['?through=2026-08-31', { tab: 'rec', through: '2026-08-31' }],
        ['?mode=advanced', { tab: 'rules' }],
        ['?mode=advanced&source=a1', { source: 'a1' }],
        ['?mode=quick&page=3&edit=x', {}],
        ['?tab=nope&filter=nope', {}],
        ['?tab=rules&filter=none&q=аренда', { tab: 'rules', filter: 'none', search: 'аренда' }],
        ['?tab=rec&through=2026-08-31&source=a1', { tab: 'rec', through: '2026-08-31', source: 'a1' }],
    ])('%s', (search, expected) => expect(readUrl(search)).toEqual({ ...empty, ...expected }));

    it('пишет только параметры открытой вкладки', () => {
        const url = { tab: 'todo', filter: 'none', search: 'x', through: '2026-08-31', source: 'a1' } as const;
        expect(toSearch(url)).toBe('?source=a1');
        expect(toSearch({ ...url, tab: 'rules' })).toBe('?tab=rules&filter=none&q=x');
        expect(toSearch({ ...url, tab: 'rec' })).toBe('?tab=rec&through=2026-08-31');
        expect(toSearch({ ...url, tab: 'accruals' })).toBe('?tab=accruals&filter=none&q=x&through=2026-08-31');
        expect(toSearch(readUrl(''))).toBe('');
    });
});

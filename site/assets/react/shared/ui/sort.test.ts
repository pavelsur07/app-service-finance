import { describe, expect, it } from 'vitest';
import { ariaSort, nextSort } from './sort';

describe('nextSort', () => {
    it('новая колонка начинает с убывания, текстовая — с возрастания', () => {
        expect(nextSort({ sort: 'md2', dir: 'desc' }, 'revenue')).toEqual({ sort: 'revenue', dir: 'desc' });
        expect(nextSort({ sort: 'md2', dir: 'desc' }, 'title', 'asc')).toEqual({ sort: 'title', dir: 'asc' });
    });

    it('повторный клик меняет направление', () => {
        expect(nextSort({ sort: 'revenue', dir: 'desc' }, 'revenue')).toEqual({ sort: 'revenue', dir: 'asc' });
        expect(nextSort({ sort: 'title', dir: 'asc' }, 'title', 'asc')).toEqual({ sort: 'title', dir: 'desc' });
    });
});

describe('ariaSort', () => {
    it('направление только у активной колонки', () => {
        expect(ariaSort({ sort: 'revenue', dir: 'asc' }, 'revenue')).toBe('ascending');
        expect(ariaSort({ sort: 'revenue', dir: 'desc' }, 'revenue')).toBe('descending');
        expect(ariaSort({ sort: 'revenue', dir: 'desc' }, 'md2')).toBeUndefined();
    });
});

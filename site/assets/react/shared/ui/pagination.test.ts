import { describe, expect, it } from 'vitest';
import { pageWindow, totalPages } from './pagination';

describe('pageWindow — как partials/_pagination', () => {
    it('до 9 страниц — все', () => {
        expect(pageWindow(3, 9)).toEqual([1, 2, 3, 4, 5, 6, 7, 8, 9]);
    });
    it('в начале — многоточие только справа', () => {
        expect(pageWindow(1, 20)).toEqual([1, 2, 3, '…', 20]);
    });
    it('в середине — окно ±2 и оба многоточия', () => {
        expect(pageWindow(10, 20)).toEqual([1, '…', 8, 9, 10, 11, 12, '…', 20]);
    });
    it('в конце — многоточие только слева', () => {
        expect(pageWindow(20, 20)).toEqual([1, '…', 18, 19, 20]);
    });
    it('соседи края — без многоточия', () => {
        expect(pageWindow(4, 20)).toEqual([1, 2, 3, 4, 5, 6, '…', 20]);
    });
});

describe('totalPages', () => {
    it('минимум одна страница', () => {
        expect(totalPages(0, 20)).toBe(1);
        expect(totalPages(41, 20)).toBe(3);
    });
});

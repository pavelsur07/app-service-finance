import { describe, expect, it } from 'vitest';
import { treeFromFlat } from '@/dds_tree_rows.js';
import { chunks, eligible, successText } from './assignment';

describe('Назначение', () => {
    it('сохраняет направление статьи из формы операции', () => {
        expect(treeFromFlat([{ id: 'a', parentId: null, name: 'А', flow: 'out' }])[0]).toMatchObject({ flow: 'out' });
    });
    it('разбивает 350 операций последовательно без потерь', () => {
        const ids = Array.from({ length: 350 }, (_, i) => i);
        expect(chunks(ids).map((part) => part.length)).toEqual([100, 100, 100, 50]);
        expect(chunks(ids).flat()).toEqual(ids);
        expect(chunks([])).toEqual([]);
    });
    it('пропускает разбивку и отличает системную статью от назначенной', () => {
        const rows = [
            { split: false, unallocated: true, category_id: 'system' },
            { split: true, unallocated: false, category_id: null },
            { split: false, unallocated: false, category_id: 'rent' },
        ];
        expect(eligible(rows, true)).toEqual([rows[0]]);
        expect(eligible(rows, false)).toEqual([rows[0], rows[2]]);
        expect(successText('category', 'Аренда', 1)).toBe('Статья «Аренда» назначена.');
    });
});

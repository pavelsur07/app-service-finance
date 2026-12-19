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
    it('назначает статью только нераспределённым операциям, даже при смешанной выборке', () => {
        const rows = [
            { split: false, unallocated: true, category_id: 'system' },
            { split: true, unallocated: false, category_id: null },
            { split: false, unallocated: false, category_id: 'rent' },
            { split: true, unallocated: true, category_id: 'system' },
            { split: false, unallocated: true, category_id: null },
        ];
        expect(eligible(rows)).toEqual([rows[0], rows[4]]);
        expect(eligible([rows[1], rows[2], rows[3]])).toEqual([]);
        expect(eligible(rows, 'counterparty')).toEqual([rows[0], rows[2], rows[4]]);
        expect(eligible(rows, 'project')).toEqual([rows[0], rows[2], rows[4]]);
        expect(eligible(rows, 'delete')).toEqual([rows[0], rows[2], rows[4]]);
        expect(successText('category', 'Аренда', 1)).toBe('Статья «Аренда» назначена.');
    });
});

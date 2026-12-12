import { describe, expect, it } from 'vitest';
import { indexTree, treeFromFlat, treeRows } from './dds_tree_rows.js';

const tree = [
    { id: 'in', name: 'Поступления', children: [{ id: 'sales', name: 'Продажи', flow: 'in' as const }] },
    {
        id: 'out',
        name: 'Расходы',
        children: [
            { id: 'office', name: 'Офис', children: [{ id: 'rent', name: 'Аренда', flow: 'out' as const }] },
            { id: 'bank', name: 'Комиссия банка', flow: 'out' as const },
        ],
    },
];
const ids = (rows: { node: { id: string } }[]): string[] => rows.map((r) => r.node.id);
const base = { q: '', collapsed: new Set<string>(), pickGroups: false, flowOk: () => true };

describe('treeRows', () => {
    it('lists groups and leaves in order; only leaves are pickable by default', () => {
        const rows = treeRows(tree, base);
        expect(ids(rows)).toEqual(['in', 'sales', 'out', 'office', 'rent', 'bank']);
        expect(rows.filter((r) => r.pickable).map((r) => r.node.id)).toEqual(['sales', 'rent', 'bank']);
        expect(rows.find((r) => r.node.id === 'out')?.count).toBe(2);
    });

    it('hides children of a collapsed group', () => {
        expect(ids(treeRows(tree, { ...base, collapsed: new Set(['office']) }))).toEqual(['in', 'sales', 'out', 'office', 'bank']);
    });

    it('search keeps matching leaves with their groups open', () => {
        const rows = treeRows(tree, { ...base, q: 'аренд', collapsed: new Set(['out']) });
        expect(ids(rows)).toEqual(['out', 'office', 'rent']);
        expect(rows.find((r) => r.node.id === 'rent')?.at).toBe(0);
    });

    it('a matching group shows its whole subtree', () => {
        expect(ids(treeRows(tree, { ...base, q: 'офис' }))).toEqual(['out', 'office', 'rent']);
    });

    it('pickGroups: a group is pickable when it matches itself, not when only a descendant does', () => {
        const all = treeRows(tree, { ...base, pickGroups: true });
        expect(all.filter((r) => r.pickable).length).toBe(all.length);
        const found = treeRows(tree, { ...base, pickGroups: true, q: 'аренд' });
        expect(found.filter((r) => r.pickable).map((r) => r.node.id)).toEqual(['rent']);
    });

    it('drops leaves rejected by flowOk and groups left empty', () => {
        expect(ids(treeRows(tree, { ...base, flowOk: (n) => n.flow !== 'in' }))).toEqual(['out', 'office', 'rent', 'bank']);
    });
});

describe('indexTree', () => {
    it('maps leaves (and groups when asked) to node and path', () => {
        expect(indexTree(tree, false).get('rent')?.path).toBe('Расходы › Офис');
        expect(indexTree(tree, false).has('office')).toBe(false);
        expect(indexTree(tree, true).get('office')?.path).toBe('Расходы');
    });
});

describe('treeFromFlat', () => {
    it('nests by parentId keeping order; orphans go to the top level', () => {
        const flat = [
            { id: 'out', name: 'Расходы', parentId: null },
            { id: 'rent', name: 'Аренда', parentId: 'out' },
            { id: 'lost', name: 'Без родителя', parentId: 'gone' },
        ];
        expect(treeFromFlat(flat)).toEqual([
            { id: 'out', name: 'Расходы', children: [{ id: 'rent', name: 'Аренда', flow: 'both' }] },
            { id: 'lost', name: 'Без родителя', flow: 'both' },
        ]);
    });
});

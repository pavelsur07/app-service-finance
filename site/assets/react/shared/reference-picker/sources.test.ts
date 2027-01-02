import { it, expect } from 'vitest';
import { treeItems } from './sources';
import type { TreeNode } from '@/dds_tree_rows.js';

const tree: TreeNode[] = [
    {
        id: 'p',
        name: 'Родитель',
        children: [
            { id: 'a', name: 'А', flow: 'in' },
            { id: 'b', name: 'Б', flow: 'both' },
        ],
    },
];
it('сохраняет направление и запрет групп при назначении', () => {
    expect(
        treeItems(tree, false, (leaf) => leaf.flow !== 'in')
            .filter((i) => i.selectable)
            .map((i) => i.id),
    ).toEqual(['b']);
    expect(
        treeItems(tree, true)
            .filter((i) => i.selectable)
            .map((i) => i.id),
    ).toEqual(['p', 'a', 'b']);
});

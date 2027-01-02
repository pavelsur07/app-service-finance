import type { TreeLeaf, TreeNode } from '@/dds_tree_rows.js';
import type { ReferenceItem } from './model';

export function treeItems(
    tree: readonly TreeNode[],
    groups: boolean,
    allow: (leaf: TreeLeaf) => boolean = () => true,
    parentId: string | null = null,
): ReferenceItem[] {
    return tree.flatMap((node): ReferenceItem[] => {
        const item = { id: node.id, name: node.name, parentId };
        if (!('children' in node)) return allow(node) ? [{ ...item, selectable: true }] : [];
        const children = treeItems(node.children, groups, allow, node.id);
        return children.length || groups ? [{ ...item, selectable: groups }, ...children] : [];
    });
}

export function byPath(id: string, text: string): ReferenceItem {
    // Сервер возвращает готовую строку. Разделитель может быть частью самого названия.
    return { id, name: text };
}

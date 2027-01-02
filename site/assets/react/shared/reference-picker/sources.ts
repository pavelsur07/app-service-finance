import type { TreeLeaf, TreeNode } from '@/dds_tree_rows.js';
import { indexItems, type ReferenceItem } from './model';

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

/** Сохранить только допустимые id и ведущие к ним ветки без расширения выбора. */
export function allowedTree(items: readonly ReferenceItem[], allowed: ReadonlySet<string>): ReferenceItem[] {
    const { all } = indexItems(items);
    const visible = new Set(allowed);
    for (const item of all) {
        if (allowed.has(item.id)) item.parents.forEach(id => visible.add(id));
    }
    return all.filter(item => visible.has(item.id)).map(({id, name, code, parentId, hint, selectable}) => ({
        id, name, code, parentId, hint, selectable: selectable && allowed.has(id),
    }));
}

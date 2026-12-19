export type Flow = 'in' | 'out' | 'both';
export interface TreeLeaf { id: string; name: string; flow: Flow }
export interface TreeGroup { id: string; name: string; children: TreeNode[] }
export type TreeNode = TreeLeaf | TreeGroup;
export interface TreeRow { group: boolean; node: TreeNode; depth: number; count: number; open: boolean; at: number; pickable: boolean }
export function treeRows(
    tree: readonly TreeNode[],
    options: { q: string; collapsed: ReadonlySet<string>; pickGroups: boolean; flowOk: (leaf: TreeLeaf) => boolean },
): TreeRow[];
export function indexTree(tree: readonly TreeNode[], pickGroups: boolean): Map<string, { node: TreeNode; path: string }>;
export function groupIds(tree: readonly TreeNode[]): string[];
export function treeFromFlat(items: readonly { id: string; name: string; parentId: string | null; flow?: Flow }[]): TreeNode[];

/**
 * Строки дерева статей для виджета выбора — общие для Twig-виджета (dds_tree_picker.js) и
 * React-версии (react/shared/ui/CategoryTreePicker.tsx). Узел: {id, name, children: […]} —
 * группа, {id, name, flow: 'in'|'out'|'both'} — лист.
 */

/**
 * Видимые строки: группы и листья в порядке дерева. Поиск — без учёта регистра по части
 * названия; найденная группа показывает всё поддерево, при поиске группы раскрыты.
 * `pickable` — лист всегда; группа — при pickGroups и если подходит сама (иначе Enter по
 * первой строке выбрал бы предка найденной статьи).
 *
 * @param {Array<object>} tree
 * @param {{q: string, collapsed: Set<string>, pickGroups: boolean, flowOk: (leaf: object) => boolean}} options
 * @returns {Array<{group: boolean, node: object, depth: number, count: number, open: boolean, at: number, pickable: boolean}>}
 */
export function treeRows(tree, { q, collapsed, pickGroups, flowOk }) {
  const query = q.trim().toLowerCase();
  const walk = (nodes, depth, force) => {
    const rows = [];
    let count = 0;
    nodes.forEach((n) => {
      const at = query ? n.name.toLowerCase().indexOf(query) : -1;
      if (n.children) {
        const sub = walk(n.children, depth + 1, force || at >= 0);
        const self = pickGroups && (!query || force || at >= 0);
        if (!sub.count && !self) return;
        const open = query ? true : !collapsed.has(String(n.id));
        rows.push({ group: true, node: n, depth, count: sub.count, open, at, pickable: self });
        if (open) rows.push(...sub.rows);
        count += sub.count + (self ? 1 : 0);
      } else {
        if (!flowOk(n)) return;
        if (query && !force && at < 0) return;
        count += 1;
        rows.push({ group: false, node: n, depth, count: 0, open: false, at, pickable: true });
      }
    });
    return { rows, count };
  };
  return walk(tree, 0, false).rows;
}

/**
 * id → {node, path} для подписи выбранного значения; группы — только при pickGroups.
 *
 * @returns {Map<string, {node: object, path: string}>}
 */
export function indexTree(tree, pickGroups, map = new Map(), trail = []) {
  tree.forEach((n) => {
    if (n.children) {
      if (pickGroups) map.set(String(n.id), { node: n, path: trail.join(' › ') });
      indexTree(n.children, pickGroups, map, trail.concat(n.name));
    } else {
      map.set(String(n.id), { node: n, path: trail.join(' › ') });
    }
  });
  return map;
}

/** id всех групп дерева (для «Свернуть всё»). */
export function groupIds(tree, acc = []) {
  tree.forEach((n) => {
    if (n.children) {
      acc.push(String(n.id));
      groupIds(n.children, acc);
    }
  });
  return acc;
}

/**
 * Дерево из плоского списка в порядке обхода ({id, name, parentId}); статья, чей родитель не
 * попал в список, — на верхнем уровне. Если направление неизвестно — 'both' (для фильтров).
 */
export function treeFromFlat(items) {
  const byId = new Map(items.map((i) => [i.id, { id: i.id, name: i.name, flow: i.flow ?? 'both' }]));
  const roots = [];
  items.forEach((i) => {
    const node = byId.get(i.id);
    const parent = i.parentId ? byId.get(i.parentId) : undefined;
    if (parent) (parent.children ||= []).push(node);
    else roots.push(node);
  });
  const finish = (n) => (n.children ? { id: n.id, name: n.name, children: n.children.map(finish) } : n);
  return roots.map(finish);
}

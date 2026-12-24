import { expect, it } from 'vitest';
import { toggleBranch } from './branches';

it('при сворачивании закрывает все вложенные уровни и сохраняет соседнюю ветку', () => {
    const rows = [{ id: 'a' }, { id: 'b', parent: 'a' }, { id: 'c', parent: 'b' }, { id: 'd' }];
    const initial = new Set(['a', 'b', 'c', 'd']);
    const collapsed = toggleBranch(rows, initial, 'a');
    expect([...collapsed]).toEqual(['d']);
    expect([...toggleBranch(rows, collapsed, 'a')]).toEqual(['d', 'a']);
    expect(initial.size).toBe(4);
});

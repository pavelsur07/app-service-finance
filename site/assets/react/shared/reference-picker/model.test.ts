import { expect, it } from 'vitest';
import { indexItems, rowsFor, toggleSelection } from './model';

const data = indexItems([
    { id: 'g', name: 'Счёт' },
    { id: 'a', name: 'Один', parentId: 'g' },
    { id: 'b', name: 'Два', parentId: 'g', code: '123' },
]);
it('ищет по пути и коду в закрытой ветке', () => {
    expect(rowsFor(data, new Set(), 'счет').map((x) => x.item.id)).toEqual(['g', 'a', 'b']);
    expect(rowsFor(data, new Set(), '123')[0].item.path).toBe('Счёт');
});
it('сворачивает полную группу и раскрывает частичный выбор', () => {
    expect(toggleSelection(data, ['a'], 'b')).toEqual(['g']);
    expect(toggleSelection(data, ['g'], 'a')).toEqual(['b']);
});

import { expect, it } from 'vitest';
import { compactSelection, indexItems, rowsFor, toggleSelection } from './model';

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

it('не возвращает одновременно группу и её потомков при выборе всех', () => {
    expect(compactSelection(data, new Set(['g', 'a', 'b']))).toEqual(['g']);
});
it('не даёт выбрать отключённое значение, не теряя исходную подпись', () => {
    const archived = indexItems([{ id: 'old', label: 'Старый', archived: true }]);
    expect(archived.map.get('old')).toMatchObject({ name: 'Старый', selectable: false });
});

it('проект имеет собственное значение даже при выборе всех вложенных проектов', () => {
    expect(toggleSelection(data, ['a'], 'b', true)).toEqual(['a', 'b']);
    expect(toggleSelection(data, ['a', 'b'], 'g', true)).toEqual(['g']);
    expect(toggleSelection(data, ['g'], 'a', true)).toEqual(['g']);
    expect(toggleSelection(data, ['g'], 'g', true)).toEqual([]);
});

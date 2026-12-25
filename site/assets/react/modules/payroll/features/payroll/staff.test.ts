import { expect, it } from 'vitest';
import { filterStaff, readStatus } from './staff';

const people = [
    { name: 'Пётр Ким', position: 'Менеджер', archived: false },
    { name: 'Ирина', position: 'Менеджер', archived: true },
];

it('ищет по имени и должности без учёта регистра и ё', () => {
    expect(filterStaff(people, ' ПЕТР ', '')).toEqual([people[0]]);
    expect(filterStaff(people, 'менедж', '')).toEqual(people);
});

it('совмещает поиск со статусом и сохраняет порядок при сбросе', () => {
    expect(filterStaff(people, 'ким', 'archived')).toEqual([]);
    expect(filterStaff(people, '', 'active')).toEqual([people[0]]);
    expect(filterStaff(people, '', 'archived')).toEqual([people[1]]);
    expect(filterStaff(people, '', '')).toEqual(people);
});

it('возвращает все статусы для неизвестного значения в адресе', () => {
    expect(readStatus('?status=archived')).toBe('archived');
    expect(readStatus('?status=other')).toBe('');
});

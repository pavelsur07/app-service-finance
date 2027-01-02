import { expect, it } from 'vitest';
import { allocationChoices } from './allocationChoices';

const choices = {
    categories: {},
    projects: { g: 'Группа', p: 'Проект', other: 'Другой' },
    centers: { a: 'А', b: 'Б' },
    pairs: { a: { g: true, p: true }, b: { p: true } },
    projectTree: [
        { id: 'g', name: 'Группа', level: 1 },
        { id: 'p', name: 'Проект', level: 2 },
        { id: 'other', name: 'Другой', level: 1 },
    ],
};
it('пересекает ЦФО по долям и премиям, группа со своей парой доступна', () => {
    const line = { shares: { p: '100' }, bonuses: { g: '42' }, center: 'a' };
    const result = allocationChoices(choices, line);
    expect(result.centers.map((c) => c.id)).toEqual(['a']);
    expect(result.projects.filter((p) => p.selectable).map((p) => p.id)).toEqual(['g', 'p']);
    expect(allocationChoices(choices, { ...line, center: '' }).projects.map((p) => p.id)).toEqual(['g', 'p', 'other']);
    expect(line.bonuses).toEqual({ g: '42' });
});

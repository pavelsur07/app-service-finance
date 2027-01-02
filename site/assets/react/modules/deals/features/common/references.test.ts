import { expect, it } from 'vitest';
import { dealChoices, changePair } from './references';

const projects = [
    { id: 'group', name: 'Общий', level: 1, selectable: false },
    { id: 'child', name: 'Проект', level: 2 },
];
const pairs = [
    { projectDirectionId: 'group', responsibilityCenterId: 'a', responsibilityCenterName: 'А' },
    { projectDirectionId: 'child', responsibilityCenterId: 'b', responsibilityCenterName: 'Б' },
];

it('не подставляет единственный ЦФО и сохраняет старую пару без изменения', () => {
    expect(changePair({ projectId: 'group', centerId: '' }, 'projectId', 'child', pairs).centerId).toBe('');
    expect(changePair({ projectId: 'group', centerId: 'legacy' }, 'projectId', 'group', pairs).centerId).toBe('legacy');
    expect(changePair({ projectId: 'group', centerId: 'a' }, 'projectId', 'child', pairs).centerId).toBe('');
    expect(changePair({ projectId: 'group', centerId: 'a' }, 'centerId', 'b', pairs).projectId).toBe('');
});
it('ограничивает обе стороны, группа даже со своей парой недоступна', () => {
    const { projectItems, centers } = dealChoices(projects, pairs, { projectId: 'group', centerId: 'a' });
    expect(centers.map((c) => c.id)).toEqual(['a']);
    expect(projectItems.map((c) => c.id)).toEqual(['group']);
    expect(projectItems[0].selectable).toBe(false);
    const branch = dealChoices(projects, pairs, { projectId: '', centerId: 'b' }).projectItems;
    expect(branch.map((c) => c.selectable)).toEqual([false, true]);
});

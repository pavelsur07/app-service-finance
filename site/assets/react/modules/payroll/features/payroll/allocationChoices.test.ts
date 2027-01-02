import { PayrollView } from './PayrollView';
import { createElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { Allocation } from './Allocation';
import { expect, it } from 'vitest';
import { allocationChoices } from './allocationChoices';

const choices = {
    categories: {},
    projects: { g: 'Группа', p: 'Проект', other: 'Другой' },
    centers: { a: 'А', b: 'Б' },
    pairs: { a: { g: true, p: true }, b: { p: true } },
    projectTree: [
        { id: 'g', name: 'Группа', level: 1, selectable: false },
        { id: 'p', name: 'Проект', level: 2 },
        { id: 'other', name: 'Другой', level: 1 },
    ],
};
it('пересекает ЦФО по долям и премиям, группа со своей парой только раскрывается', () => {
    const line = { shares: { p: '100' }, bonuses: { g: '42' }, center: 'a' };
    const result = allocationChoices(choices, line);
    expect(result.centers.map((c) => c.id)).toEqual(['a']);
    expect(result.projects.filter((p) => p.selectable).map((p) => p.id)).toEqual(['p']);
    expect(allocationChoices(choices, { ...line, center: '' }).projects.map((p) => p.id)).toEqual(['g', 'p', 'other']);
    expect(line.bonuses).toEqual({ g: '42' });
});

it('не предлагает добавить группу, когда все конкретные проекты уже заняты', () => {
    const line = { id: 'e', name: 'Иван', position: '', category: '', fixed: '10', bonus: '0',
        center: 'a', shares: { p: '100' }, bonuses: {} };
    const html = renderToStaticMarkup(createElement(Allocation, { line, choices, monthly: true, update: () => undefined }));
    expect(html).not.toContain('Добавить проект');
});

it('системный проект с дочерним проектом доступен по признаку сервера', () => {
    const projectTree = choices.projectTree.map(p => ({ ...p, selectable: true }));
    const result = allocationChoices({ ...choices, projectTree }, { center: 'a', shares: {}, bonuses: {} });
    expect(result.projects.filter(p => p.selectable).map(p => p.id)).toEqual(['g', 'p']);
});

it('показывает ошибку в строке переноса, но сохраняет прежнюю группу в том же месяце', () => {
    const line = { id: 'e', name: 'Иван', position: '', category: '', fixed: '10', bonus: '0',
        center: 'a', shares: { g: '100' }, bonuses: {} };
    const noop = () => undefined;
    const render = (saved: boolean) => renderToStaticMarkup(createElement(PayrollView, {
        lines: [line], fields: {}, choices, employees: [], month: '2027-01', staffTab: false,
        sheet: { version: saved ? 1 : 0, lines: saved ? [line] : [], document: null, summary: {} },
        historical: false, history: [], previous: [], reviewKey: '', cashUrl: '', newId: '', csrf: '',
        change: noop, edit: noop, save: noop, confirm: noop, dirty: !saved, busy: false,
    }));
    expect(render(false)).toContain('Выберите конкретный проект. Для общих сумм есть проект „Общий“');
    expect(render(true)).not.toContain('Выберите конкретный проект');
});

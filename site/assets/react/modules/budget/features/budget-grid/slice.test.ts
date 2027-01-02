import { describe, expect, it } from 'vitest';
import type { BudgetPair } from './budget-grid.types';
import { centerOptions, initialSlice, projectOptions, projectTree, sliceKey, sliceParams, sliceScope, sliceSumLabel, sliceToPair } from './slice';

const pair = (project: string, center: string, system = false): BudgetPair => ({
    projectDirectionId: project,
    responsibilityCenterId: center,
    label: `${project} × ${center}`,
    projectName: `Проект ${project}`,
    centerName: `ЦФО ${center}`,
    system,
});

// Общий×Общий (системная), WB×Общий, WB×Склад, Сайт×Склад.
const PAIRS = [pair('wb', 'gen'), pair('gen', 'gen', true), pair('wb', 'stock'), pair('site', 'stock')];

describe('initialSlice', () => {
    it('по умолчанию — все проекты и ЦФО', () => {
        expect(initialSlice(PAIRS, '')).toEqual({ project: null, center: null });
    });

    it('пара и одно измерение из адреса', () => {
        expect(initialSlice(PAIRS, '?project=wb&center=stock')).toEqual({ project: 'wb', center: 'stock' });
        expect(initialSlice(PAIRS, '?project=wb&center=all')).toEqual({ project: 'wb', center: null });
        expect(initialSlice(PAIRS, '?project=all&center=stock')).toEqual({ project: null, center: 'stock' });
        expect(initialSlice(PAIRS, '?project=all&center=all')).toEqual({ project: null, center: null });
    });

    it('старый адрес ?all=1 — сумма всех пар', () => {
        expect(initialSlice(PAIRS, '?all=1')).toEqual({ project: null, center: null });
    });

    it('недопустимое — все проекты и ЦФО', () => {
        for (const search of ['?project=site&center=gen', '?project=nope&center=all', '?project=wb']) {
            expect(initialSlice(PAIRS, search)).toEqual({ project: null, center: null });
        }
    });

    it('одна пара — она, адрес не читается; пар нет — сумма', () => {
        expect(initialSlice([pair('a', 'b')], '?project=all&center=all')).toEqual({ project: 'a', center: 'b' });
        expect(initialSlice([], '')).toEqual({ project: null, center: null });
    });
});

describe('взаимное ограничение', () => {
    it('проекты при выбранном ЦФО — только из пар, без повторов', () => {
        expect(projectOptions(PAIRS, 'stock').map((o) => o.id)).toEqual(['wb', 'site']);
        expect(projectOptions(PAIRS, null).map((o) => o.id)).toEqual(['wb', 'gen', 'site']);
    });

    it('ЦФО при выбранном проекте', () => {
        expect(centerOptions(PAIRS, 'wb')).toEqual([{ id: 'gen', name: 'ЦФО gen' }, { id: 'stock', name: 'ЦФО stock' }]);
        expect(centerOptions(PAIRS, 'site').map((o) => o.id)).toEqual(['stock']);
    });
});

describe('разрез → пара, адрес, подпись', () => {
    it('пара только при обоих измерениях', () => {
        expect(sliceToPair({ project: 'wb', center: 'gen' })).toEqual({ projectDirectionId: 'wb', responsibilityCenterId: 'gen' });
        expect(sliceToPair({ project: 'wb', center: null })).toBeNull();
    });

    it('«все» — all в адресе и ключе', () => {
        expect(sliceParams({ project: null, center: 'gen' })).toEqual({ project: 'all', center: 'gen' });
        expect(sliceKey({ project: 'wb', center: null })).toBe('wb|all');
    });

    it('подпись для печати называет проект и ЦФО', () => {
        expect(sliceScope(PAIRS, { project: 'wb', center: 'stock' })).toBe('Проект: Проект wb · ЦФО: ЦФО stock');
        expect(sliceScope(PAIRS, { project: 'wb', center: null })).toBe('Проект: Проект wb · ЦФО: Все ЦФО');
        expect(sliceScope(PAIRS, { project: null, center: null })).toBe('Проект: Все проекты · ЦФО: Все ЦФО');
    });

    it('подпись суммы', () => {
        expect(sliceSumLabel(PAIRS, { project: 'wb', center: null })).toBe('по проекту «Проект wb», все ЦФО');
        expect(sliceSumLabel(PAIRS, { project: null, center: 'stock' })).toBe('по ЦФО «ЦФО stock», все проекты');
        expect(sliceSumLabel(PAIRS, { project: null, center: null })).toBe('по всем проектам и ЦФО');
    });
});

it('в разрезе только проекты со своей парой, остальные предки раскрываются', () => {
    const projectPath = ['group', 'sub', 'wb'].map(id => ({ id, name: id }));
    const pairs = [{ ...pair('wb', 'stock'), projectPath }, pair('group', 'gen')];
    expect(projectTree(pairs, null).filter(i => i.selectable).map(i => i.id)).toEqual(['group', 'wb']);
    expect(projectTree(pairs, 'stock').map(i => [i.id, i.parentId, i.selectable])).toEqual([
        ['group', null, false], ['sub', 'group', false], ['wb', 'sub', true],
    ]);
});

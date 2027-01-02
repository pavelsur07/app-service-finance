import { allowedTree } from '@/react/shared/reference-picker/sources';
import type { Choices, Line } from './payroll.types';

export function allocationChoices(choices: Choices, line: Pick<Line, 'center' | 'shares' | 'bonuses'>) {
    const allocated = [...Object.keys(line.shares), ...Object.keys(line.bonuses)].filter(Boolean);
    const centers = Object.entries(choices.centers)
        .filter(([id]) => allocated.every((project) => choices.pairs[id]?.[project]))
        .map(([id, name]) => ({ id, name }));
    const all = Object.entries(choices.projects).map(([id, name]) => ({ id, name }));
    const allowed = new Set(all.filter((p) => !line.center || choices.pairs[line.center]?.[p.id]).map((p) => p.id));
    const projects = allowedTree(choices.projectTree ?? all, allowed);
    return { projects, centers };
}

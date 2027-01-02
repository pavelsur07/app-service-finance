import { allowedTree } from '@/react/shared/reference-picker/sources';
import type { ReferenceItem } from '@/react/shared/reference-picker/model';
import type { FinancialCard } from '../deal-card/financial';

type Pairs = NonNullable<FinancialCard['choices']>['pairs'];
export interface Pair {
    projectId: string;
    centerId: string;
}

export function dealChoices(projects: ReferenceItem[], pairs: Pairs, pair: Pair) {
    const centers = new Map<string, { id: string; name: string }>();
    const allowed = new Set<string>();
    for (const p of pairs) {
        if (!pair.projectId || p.projectDirectionId === pair.projectId) {
            centers.set(p.responsibilityCenterId, { id: p.responsibilityCenterId, name: p.responsibilityCenterName });
        }
        if (p.responsibilityCenterId === pair.centerId) allowed.add(p.projectDirectionId);
    }
    return { projectItems: pair.centerId ? allowedTree(projects, allowed) : projects, centers: [...centers.values()] };
}

export function changePair(pair: Pair, key: keyof Pair, id: string, pairs: Pairs): Pair {
    if (pair[key] === id) return pair;
    const next = { ...pair, [key]: id };
    if (
        next.centerId &&
        !pairs.some((p) => p.projectDirectionId === next.projectId && p.responsibilityCenterId === next.centerId)
    ) {
        if (key === 'projectId') next.centerId = '';
        else next.projectId = '';
    }
    return next;
}
export function plOptions(
    choices: { categories: { id: string; name: string; flow: string }[]; categoryTree?: ReferenceItem[] },
    flow: string,
) {
    const allowed = choices.categories.filter((c) => c.flow === flow);
    return allowedTree(choices.categoryTree ?? allowed, new Set(allowed.map((i) => i.id)));
}

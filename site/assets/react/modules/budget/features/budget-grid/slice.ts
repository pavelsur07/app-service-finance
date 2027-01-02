import type { ReferenceItem } from '@/react/shared/reference-picker/model';
import type { BudgetPair, SelectedPair } from './budget-grid.types';

/** Разрез сетки: `null` — все по измерению. Обе заданы — активная пара (ввод), иначе сумма (просмотр). */
export interface BudgetSlice {
    project: string | null;
    center: string | null;
}

export interface SliceOption {
    id: string;
    name: string;
}

export const sliceToPair = (slice: BudgetSlice): SelectedPair | null =>
    slice.project !== null && slice.center !== null
        ? { projectDirectionId: slice.project, responsibilityCenterId: slice.center }
        : null;

const unique = (options: SliceOption[]): SliceOption[] => {
    const seen = new Map<string, SliceOption>();
    for (const option of options) {
        if (!seen.has(option.id)) {
            seen.set(option.id, option);
        }
    }

    return [...seen.values()];
};

/** Проекты, допустимые при выбранном ЦФО (все — если ЦФО «все»). */
export const projectOptions = (pairs: BudgetPair[], center: string | null): SliceOption[] =>
    unique(pairs.filter((pair) => center === null || pair.responsibilityCenterId === center)
        .map((pair) => ({ id: pair.projectDirectionId, name: pair.projectName })));

/** ЦФО, допустимые при выбранном проекте (все — если проект «все»). */
export const centerOptions = (pairs: BudgetPair[], project: string | null): SliceOption[] =>
    unique(pairs.filter((pair) => project === null || pair.projectDirectionId === project)
        .map((pair) => ({ id: pair.responsibilityCenterId, name: pair.centerName })));

const ALL: BudgetSlice = { project: null, center: null };

/**
 * Разрез из адреса (`?project=…&center=…`, `all` — все): обе части должны быть допустимы, иначе,
 * как и без параметров, — все проекты и ЦФО. У компании с одной парой — она: ввод открыт сразу.
 */
export function initialSlice(pairs: BudgetPair[], search: string): BudgetSlice {
    const [first] = pairs;
    if (first === undefined) {
        return ALL;
    }
    if (pairs.length === 1) {
        return { project: first.projectDirectionId, center: first.responsibilityCenterId };
    }
    const query = new URLSearchParams(search);
    const project = query.get('project');
    const center = query.get('center');
    if (project === null || center === null) {
        return ALL;
    }
    const slice: BudgetSlice = { project: project === 'all' ? null : project, center: center === 'all' ? null : center };
    const valid = pairs.some((pair) => (slice.project === null || pair.projectDirectionId === slice.project)
        && (slice.center === null || pair.responsibilityCenterId === slice.center));

    return valid ? slice : ALL;
}

/** Параметры адреса и запроса сетки: `all` — все по измерению. */
export const sliceParams = (slice: BudgetSlice): Record<string, string> => ({
    project: slice.project ?? 'all',
    center: slice.center ?? 'all',
});

export const sliceKey = (slice: BudgetSlice): string => `${slice.project ?? 'all'}|${slice.center ?? 'all'}`;

/** Подпись разреза на распечатке: пилюли там скрыты. */
export function sliceScope(pairs: BudgetPair[], slice: BudgetSlice): string {
    const project = slice.project === null ? 'Все проекты' : pairs.find((pair) => pair.projectDirectionId === slice.project)?.projectName ?? '';
    const center = slice.center === null ? 'Все ЦФО' : pairs.find((pair) => pair.responsibilityCenterId === slice.center)?.centerName ?? '';

    return `Проект: ${project} · ЦФО: ${center}`;
}

/** Подпись суммы для подсказки режима просмотра. */
export function sliceSumLabel(pairs: BudgetPair[], slice: BudgetSlice): string {
    if (slice.project !== null) {
        const name = pairs.find((pair) => pair.projectDirectionId === slice.project)?.projectName ?? '';

        return `по проекту «${name}», все ЦФО`;
    }
    if (slice.center !== null) {
        const name = pairs.find((pair) => pair.responsibilityCenterId === slice.center)?.centerName ?? '';

        return `по ЦФО «${name}», все проекты`;
    }

    return 'по всем проектам и ЦФО';
}

export function projectTree(pairs: BudgetPair[], center: string | null): ReferenceItem[] {
    const allowed = new Set(projectOptions(pairs, center).map(item => item.id));
    const tree = new Map<string, ReferenceItem>();
    for (const pair of pairs) {
        if (!allowed.has(pair.projectDirectionId)) continue;
        const path = pair.projectPath ?? [{ id: pair.projectDirectionId, name: pair.projectName }];
        let parentId: string | null = null;
        for (const item of path) {
            tree.set(item.id, { ...item, parentId, selectable: allowed.has(item.id) });
            parentId = item.id;
        }
    }
    return [...tree.values()];
}

import { pluralRu } from '@/react/shared/format/plural';
import type { Category } from './plCategories.types';

export interface TreeRow {
    item: Category;
    depth: number;
    childCount: number;
    open: boolean;
    /** Совпала с поиском (а не показана как предок совпавшей). */
    hit: boolean;
    first: boolean;
    last: boolean;
}

const normalize = (text: string): string => text.trim().toLowerCase().replaceAll('ё', 'е');

function groupByParent(items: readonly Category[]): Map<string | null, Category[]> {
    const groups = new Map<string | null, Category[]>();
    for (const item of items) {
        const siblings = groups.get(item.parentId);
        if (siblings) {
            siblings.push(item);
        } else {
            groups.set(item.parentId, [item]);
        }
    }

    return groups;
}

/** Статьи, у которых есть вложенные. */
export function parentIds(items: readonly Category[]): string[] {
    const groups = groupByParent(items);

    return items.filter((item) => groups.has(item.id)).map((item) => item.id);
}

/** По умолчанию раскрыт первый уровень. */
export const defaultOpen = (items: readonly Category[]): string[] => items.filter((item) => item.parentId === null).map((item) => item.id);

export const isSearch = (query: string): boolean => normalize(query) !== '';

/** Поиск по названию и коду без учёта регистра и «ё». */
export function matches(item: Category, query: string): boolean {
    const needle = normalize(query);

    return normalize(item.name).includes(needle) || normalize(item.code ?? '').includes(needle);
}

/** Видимые строки: раскрытые ветки, а при поиске — совпавшие статьи и их предки. */
export function visibleRows(items: readonly Category[], open: ReadonlySet<string>, query: string): TreeRow[] {
    const groups = groupByParent(items);
    const searching = isSearch(query);
    const walk = (parentId: string | null, depth: number): TreeRow[] => {
        const siblings = groups.get(parentId) ?? [];

        return siblings.flatMap((item, index) => {
            const childCount = groups.get(item.id)?.length ?? 0;
            const hit = searching && matches(item, query);
            const nested = searching || open.has(item.id) ? walk(item.id, depth + 1) : [];
            if (searching && !hit && nested.length === 0) {
                return [];
            }

            return [{ item, depth, childCount, open: nested.length > 0, hit, first: index === 0, last: index === siblings.length - 1 }, ...nested];
        });
    };

    return walk(null, 0);
}

export const formulaText = (formula: string): string => `= ${formula.replace(/ - /g, ' − ').replace(/ \* /g, ' × ')}`;

/** «312 операций, 1 связь»; итоги и показатели сами в документах не используются. */
export function usageText(item: Category): string {
    if (item.type !== 'LEAF_INPUT') {
        return '';
    }
    const { documentOperations: operations, links } = item;
    const parts = [
        operations > 0 ? `${operations} ${pluralRu(operations, ['операция', 'операции', 'операций'])}` : '',
        links > 0 ? `${links} ${pluralRu(links, ['связь', 'связи', 'связей'])}` : '',
    ].filter((part) => part !== '');

    return parts.join(', ') || 'не используется';
}

/** «27 статей · 5 показателей». */
export function totalText(items: readonly Category[]): string {
    const kpi = items.filter((item) => item.type === 'KPI').length;

    return `${items.length} ${pluralRu(items.length, ['статья', 'статьи', 'статей'])} · ${kpi} ${pluralRu(kpi, ['показатель', 'показателя', 'показателей'])}`;
}

/** «неизвестный код X» / «неизвестные коды X, Y». */
export const unknownCodesText = (codes: readonly string[]): string => `${codes.length > 1 ? 'неизвестные коды' : 'неизвестный код'} ${codes.join(', ')}`;

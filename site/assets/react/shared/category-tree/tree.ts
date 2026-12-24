/** Узел дерева справочника: список приходит в порядке обхода, родитель перед вложенными. */
export interface TreeItem {
    id: string;
    parentId: string | null;
    name: string;
    code: string | null;
}

export interface TreeRow<T extends TreeItem> {
    item: T;
    depth: number;
    childCount: number;
    open: boolean;
    /** Совпала с поиском (а не показана как предок совпавшей). */
    hit: boolean;
    first: boolean;
    last: boolean;
}

const normalize = (text: string): string => text.trim().toLowerCase().replaceAll('ё', 'е');

function groupByParent<T extends TreeItem>(items: readonly T[]): Map<string | null, T[]> {
    const groups = new Map<string | null, T[]>();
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
export function parentIds(items: readonly TreeItem[]): string[] {
    const groups = groupByParent(items);

    return items.filter((item) => groups.has(item.id)).map((item) => item.id);
}

/** По умолчанию раскрыт первый уровень. */
export const defaultOpen = (items: readonly TreeItem[]): string[] => items.filter((item) => item.parentId === null).map((item) => item.id);

export const isSearch = (query: string): boolean => normalize(query) !== '';

/** Поиск по названию и коду без учёта регистра и «ё». */
export function matches(item: TreeItem, query: string): boolean {
    const needle = normalize(query);

    return normalize(item.name).includes(needle) || normalize(item.code ?? '').includes(needle);
}

/** Видимые строки: раскрытые ветки, а при поиске — совпавшие статьи и их предки. */
export function visibleRows<T extends TreeItem>(items: readonly T[], open: ReadonlySet<string>, query: string): TreeRow<T>[] {
    const groups = groupByParent(items);
    const searching = isSearch(query);
    const walk = (parentId: string | null, depth: number): TreeRow<T>[] => {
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

export type SortDir = 'asc' | 'desc';

export interface SortState<S extends string = string> {
    sort: S;
    dir: SortDir;
}

/**
 * Сортировка после клика по заголовку колонки: повторный клик меняет направление,
 * новая колонка начинает с `first` (числа — с убывания, текст — с возрастания).
 */
export function nextSort<S extends string>(current: SortState<S>, column: S, first: SortDir = 'desc'): SortState<S> {
    if (current.sort !== column) {
        return { sort: column, dir: first };
    }

    return { sort: column, dir: current.dir === 'asc' ? 'desc' : 'asc' };
}

/** Значение `aria-sort` заголовка колонки. */
export function ariaSort<S extends string>(current: SortState<S>, column: S): 'ascending' | 'descending' | undefined {
    if (current.sort !== column) {
        return undefined;
    }

    return current.dir === 'asc' ? 'ascending' : 'descending';
}

export interface ListState {
    isActive: string;
    page: number;
    kind: string;
    q: string;
}
export function readState(search: string): ListState {
    const p = new URLSearchParams(search);
    const page = Number(p.get('page'));
    return {
        isActive: p.get('isActive') ?? '1',
        page: Number.isSafeInteger(page) && page > 0 ? page : 1,
        kind: p.get('kind') ?? '',
        q: p.get('q')?.trim() ?? '',
    };
}
export function toSearch({ isActive, page, kind, q }: ListState): string {
    const p = new URLSearchParams();
    if (isActive !== '1') p.set('isActive', isActive);
    if (kind) p.set('kind', kind);
    if (q) p.set('q', q);
    if (page > 1) p.set('page', String(page));
    const query = p.toString();
    return query ? '?' + query : '';
}
export function apiSearch(state: ListState): string {
    const p = new URLSearchParams(toSearch(state));
    p.set('isActive', state.isActive);
    return '?' + p;
}

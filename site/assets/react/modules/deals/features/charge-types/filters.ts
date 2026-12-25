/** Параметры адреса — те же имена, что у прежней страницы и `GET /api/deals/charge-types`. */
export interface ListState {
    /** `1` — активные, `0` — неактивные, пусто — все; чужое значение отклонит API (422). */
    isActive: string;
    page: number;
}

export const ACTIVITY_OPTIONS = [
    { id: '1', label: 'Активные' },
    { id: '0', label: 'Неактивные' },
] as const;

export function readState(search: string): ListState {
    const params = new URLSearchParams(search);
    const page = Number.parseInt(params.get('page') ?? '', 10);

    return { isActive: params.get('isActive')?.trim() ?? '', page: Number.isFinite(page) && page > 0 ? page : 1 };
}

/** Адрес из состояния: пустой фильтр и первая страница не пишутся. */
export function toSearch({ isActive, page }: ListState): string {
    const params = new URLSearchParams();
    if (isActive !== '') {
        params.set('isActive', isActive);
    }
    if (page > 1) {
        params.set('page', String(page));
    }
    const query = params.toString();

    return query === '' ? '' : `?${query}`;
}

export function activityLabel(isActive: string): string {
    return ACTIVITY_OPTIONS.find((option) => option.id === isActive)?.label ?? isActive;
}

export interface ReportQuery {
    from: string;
    to: string;
    group: string;
    view?: 'rub' | 'currencies';
    /** Признаки отбора сервер присылает вместе со списками; в адрес их ставит `reportUrl`. */
    projectFiltersPresent?: number;
    projectDirectionIds?: string[];
    responsibilityCenterFiltersPresent?: number;
    responsibilityCenterIds?: string[];
    responsibilityCenterId?: string;
    reconcile?: string;
    activity?: string;
    currency?: string;
}

/** База нормализована сервером. Нет ключа — выбраны все, маркер без ключей — явный пустой выбор. */
export function reportUrl(base: ReportQuery, change: Partial<ReportQuery>): string {
    const { projectFiltersPresent: _projects, responsibilityCenterFiltersPresent: _centers, ...filters } = base;
    const next = { ...filters, ...change };
    if ('responsibilityCenterIds' in change) {
        delete next.responsibilityCenterId;
    }
    const query = new URLSearchParams();
    for (const [key, value] of Object.entries(next)) {
        if (Array.isArray(value)) {
            query.set(key === 'projectDirectionIds' ? 'projectFiltersPresent' : 'responsibilityCenterFiltersPresent', '1');
            for (const id of value) query.append(key + '[]', id);
        } else if (value !== undefined) {
            query.set(key, String(value));
        }
    }

    return '?' + query.toString();
}

/** Выбор из списка для адреса: все — без перечня id, иначе старая ссылка не включала бы новые проекты и ЦФО. */
export function picked(ids: string[], available: number): string[] | undefined {
    return ids.length === available ? undefined : ids;
}

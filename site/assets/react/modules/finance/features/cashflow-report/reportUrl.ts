export interface ReportQuery {
    from: string;
    to: string;
    group: string;
    view?: 'rub' | 'currencies';
    projectDirectionIds?: string[];
    responsibilityCenterIds?: string[];
    responsibilityCenterId?: string;
    reconcile?: string;
    activity?: string;
    currency?: string;
}

/** База нормализована сервером. Маркер без ключей означает явный пустой выбор. */
export function reportUrl(base: ReportQuery, change: Partial<ReportQuery>): string {
    const next = { ...base, ...change };
    if (change.responsibilityCenterIds) {
        delete next.responsibilityCenterId;
    }
    const query = new URLSearchParams();
    for (const [key, value] of Object.entries(next)) {
        if (Array.isArray(value)) {
            query.set(key === 'projectDirectionIds' ? 'projectFiltersPresent' : 'responsibilityCenterFiltersPresent', '1');
            for (const id of value) query.append(key + '[]', id);
        } else if (value !== undefined) {
            query.set(key, value);
        }
    }

    return '?' + query.toString();
}

export function isSelectionActive(ids: readonly string[] | undefined, available: number): boolean {
    return ids !== undefined && (ids.length === 0 || ids.length !== available);
}

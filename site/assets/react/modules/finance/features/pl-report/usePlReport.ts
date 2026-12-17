import { useEffect, useState } from 'react';
import { ApiError, apiFetch } from '@/api/client';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import { exportSearch, toSearch, withoutDimensions } from './filters';
import type { NamedRef, PlReport, PlReportFilters, PlReportPageProps } from './pl-report.types';

/** Состояние — сама строка запроса: старые ссылки разбирает только сервер. */
const asIs = (search: string): string => search;

export interface PlReportState {
    /** Панель фильтров: меняется сразу, после ответа — как применил сервер. */
    filters: PlReportFilters;
    /** Справочники фильтров: обновляются с каждым ответом, иначе новый проект превратил бы «Все» в отбор. */
    projects: readonly NamedRef[];
    centers: readonly NamedRef[];
    /** «Назад» / «Вперёд»: панель ещё от другого адреса — до ответа сервера менять её нельзя. */
    stale: boolean;
    /** Строка запроса для XLSX и JSON. */
    exportSearch: string;
    report: PlReport | null;
    loading: boolean;
    error: string | null;
    change: (patch: Partial<PlReportFilters>) => void;
    reload: () => void;
}

/** Отчёт ОПиУ: состояние в адресе, данные — с API; ответ устаревшего запроса отбрасывается. */
export function usePlReport({ companyId, filters: initialFilters, projects, centers, routes }: PlReportPageProps): PlReportState {
    const { state: search, navigate } = useUrlState(asIs, asIs);
    const [panel, setPanel] = useState({ search, filters: initialFilters, projects, centers });
    const [report, setReport] = useState<PlReport | null>(null);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);
    const [reloadKey, setReloadKey] = useState(0);

    useEffect(() => {
        const controller = new AbortController();
        setLoading(true);
        apiFetch<PlReport>(`${routes.api}${search === '' ? '?' : `${search}&`}company=${companyId}`, { signal: controller.signal }).then(
            (loaded) => {
                setReport(loaded);
                setPanel({ search, filters: loaded.filters, projects: loaded.projects, centers: loaded.centers });
                setError(null);
                setLoading(false);
            },
            (e: unknown) => {
                if (controller.signal.aborted) {
                    return;
                }
                // Активную компанию сменили в другой вкладке: страница открывается заново, уже для неё.
                if (e instanceof ApiError && e.code === 'company_changed') {
                    window.location.assign(withoutDimensions(search));

                    return;
                }
                // Таблицу под ошибкой не показываем: она от прежнего отбора.
                setReport(null);
                setError(e instanceof ApiError ? e.message : 'Не удалось загрузить отчёт.');
                setLoading(false);
            },
        );

        return () => controller.abort();
    }, [routes.api, companyId, search, reloadKey]);

    const stale = panel.search !== search;

    return {
        filters: panel.filters,
        projects: panel.projects,
        centers: panel.centers,
        stale,
        exportSearch: stale ? search : exportSearch(search, panel.filters),
        report,
        loading,
        error,
        change: (patch) => {
            const next = { ...panel.filters, ...patch };
            const nextSearch = toSearch(next, panel.projects, panel.centers);
            setPanel({ ...panel, search: nextSearch, filters: next });
            navigate(nextSearch);
        },
        reload: () => setReloadKey((key) => key + 1),
    };
}

import { useEffect, useState } from 'react';
import { ApiError, apiFetch } from '@/api/client';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import { toSearch } from './filters';
import type { PlReport, PlReportFilters, PlReportPageProps } from './pl-report.types';

/** Состояние — сама строка запроса: старые ссылки разбирает только сервер. */
const asIs = (search: string): string => search;

export interface PlReportState {
    /** Панель фильтров: меняется сразу, после ответа — как применил сервер. */
    filters: PlReportFilters;
    /** Строка запроса страницы — её же принимают XLSX и JSON. */
    search: string;
    report: PlReport | null;
    loading: boolean;
    error: string | null;
    change: (patch: Partial<PlReportFilters>) => void;
    reload: () => void;
}

/** Отчёт ОПиУ: состояние в адресе, данные — с API; ответ устаревшего запроса отбрасывается. */
export function usePlReport({ companyId, filters: initialFilters, projects, centers, routes }: PlReportPageProps): PlReportState {
    const { state: search, navigate } = useUrlState(asIs, asIs);
    const [filters, setFilters] = useState(initialFilters);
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
                setFilters(loaded.filters);
                setError(null);
                setLoading(false);
            },
            (e: unknown) => {
                if (controller.signal.aborted) {
                    return;
                }
                // Активную компанию сменили в другой вкладке: страница перечитывается целиком.
                if (e instanceof ApiError && e.code === 'company_changed') {
                    window.location.reload();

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

    return {
        filters,
        search,
        report,
        loading,
        error,
        change: (patch) => {
            const next = { ...filters, ...patch };
            setFilters(next);
            navigate(toSearch(next, projects, centers));
        },
        reload: () => setReloadKey((key) => key + 1),
    };
}

import { useEffect, useState } from 'react';
import { useResource } from '@/react/shared/lib/useResource';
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
    /** Адрес из истории до перезагрузки: панель ещё от другого адреса — до ответа сервера менять её нельзя. */
    stale: boolean;
    /** Строка запроса для XLSX и JSON. */
    exportSearch: string;
    report: PlReport | null;
    loading: boolean;
    error: string | null;
    change: (patch: Partial<PlReportFilters>) => void;
    reload: () => void;
}

/** Что остров помнит между ответами. */
interface Memory {
    /** Фильтры адресов, где уже были: «Назад» показывает их сразу, не дожидаясь сервера. */
    filters: ReadonlyMap<string, PlReportFilters>;
    /** Фильтры последнего ответа или выбора: их панель показывает для адреса, которого остров не помнит. */
    shown: PlReportFilters;
    /** Самые свежие справочники, одни на все адреса: по устаревшим «Все» стало бы отбором. */
    projects: readonly NamedRef[];
    centers: readonly NamedRef[];
}

/** Отчёт ОПиУ: состояние в адресе, данные — с API. */
export function usePlReport({ companyId, filters: initialFilters, projects, centers, routes }: PlReportPageProps): PlReportState {
    const { state: search, navigate } = useUrlState(asIs, asIs);
    const urlFor = (target: string): string => `${routes.api}${target === '' ? '?' : `${target}&`}company=${companyId}`;
    const url = urlFor(search);
    const [memory, setMemory] = useState<Memory>(() => ({ filters: new Map([[url, initialFilters]]), shown: initialFilters, projects, centers }));
    const { data: report, dataUrl, loading, error, reload } = useResource<PlReport>(url, ({ code }) => {
        // Активную компанию сменили в другой вкладке: страница открывается заново, уже для неё.
        if (code !== 'company_changed') {
            return false;
        }
        window.location.assign(withoutDimensions(search));

        return true;
    });

    useEffect(() => {
        if (report !== null && dataUrl !== null) {
            setMemory((prev) => ({
                filters: new Map(prev.filters).set(dataUrl, report.filters), shown: report.filters, projects: report.projects, centers: report.centers,
            }));
        }
    }, [report, dataUrl]);

    // Ответ сервера точнее запомненного. Адрес не знаком (история до перезагрузки) — панель прежняя, менять её нельзя.
    const known = report !== null && dataUrl === url ? report.filters : memory.filters.get(url);
    const stale = known === undefined;
    const filters = known ?? memory.shown;
    const refs = report ?? memory;

    return {
        filters,
        projects: refs.projects,
        centers: refs.centers,
        stale,
        exportSearch: stale ? search : exportSearch(search, filters),
        report,
        loading,
        error,
        change: (patch) => {
            const next = { ...filters, ...patch };
            const nextSearch = toSearch(next, refs.projects, refs.centers);
            setMemory((prev) => ({ ...prev, filters: new Map(prev.filters).set(urlFor(nextSearch), next), shown: next }));
            navigate(nextSearch);
        },
        reload,
    };
}

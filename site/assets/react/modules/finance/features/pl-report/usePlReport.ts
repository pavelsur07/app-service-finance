import { useState } from 'react';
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

/** Фильтры вместе со справочниками, от которых они выбраны: по чужим справочникам «Все» стало бы отбором. */
type Panel = Pick<PlReport, 'filters' | 'projects' | 'centers'>;

const panelOf = ({ filters, projects, centers }: Panel): Panel => ({ filters, projects, centers });

/** Отчёт ОПиУ: состояние в адресе, данные — с API. */
export function usePlReport({ companyId, filters, projects, centers, routes }: PlReportPageProps): PlReportState {
    const { state: search, navigate } = useUrlState(asIs, asIs);
    // Панели адресов, где уже были: «Назад» показывает прежние фильтры сразу, не дожидаясь сервера.
    const [panels, setPanels] = useState<ReadonlyMap<string, Panel>>(() => new Map([[search, { filters, projects, centers }]]));
    const url = `${routes.api}${search === '' ? '?' : `${search}&`}company=${companyId}`;
    const { data: report, dataUrl, loading, error, reload } = useResource<PlReport>(url, ({ code }) => {
        // Активную компанию сменили в другой вкладке: страница открывается заново, уже для неё.
        if (code !== 'company_changed') {
            return false;
        }
        window.location.assign(withoutDimensions(search));

        return true;
    });

    // Ответ сервера точнее запомненного. Адрес не знаком (история до перезагрузки) — панель прежняя, менять её нельзя.
    const known = report !== null && dataUrl === url ? panelOf(report) : panels.get(search);
    const stale = known === undefined;
    const panel = known ?? report ?? { filters, projects, centers };

    return {
        ...panelOf(panel),
        stale,
        exportSearch: stale ? search : exportSearch(search, panel.filters),
        report,
        loading,
        error,
        change: (patch) => {
            const next = { ...panelOf(panel), filters: { ...panel.filters, ...patch } };
            const nextSearch = toSearch(next.filters, next.projects, next.centers);
            setPanels(new Map([...panels, [search, panelOf(panel)], [nextSearch, next]]));
            navigate(nextSearch);
        },
        reload,
    };
}

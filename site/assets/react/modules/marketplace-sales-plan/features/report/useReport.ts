import { useResource } from '@/react/shared/lib/useResource';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import type { Report, ReportPageProps } from './report.types';
import { apiSearch, periodOf, readState, toSearch } from './state';
import type { Period, ReportState } from './state';

export interface ReportScreen {
    state: ReportState;
    /** Период запроса: из адреса или по умолчанию. */
    period: Period;
    report: Report | null;
    loading: boolean;
    error: string | null;
    /** Сервер отверг параметры (400/422): повтор не поможет, поможет сброс. */
    invalidFilters: boolean;
    /** Новый отбор или сортировка — с первой страницы, запись в историю браузера. */
    change: (patch: Partial<ReportState>) => void;
    /** Адрес после `change` — для ссылок (новая вкладка). */
    hrefWith: (patch: Partial<ReportState>) => string;
    setPage: (page: number) => void;
    hrefForPage: (page: number) => string;
    reload: () => void;
}

/** «РнП»: состояние в адресе, данные — с API; страница за концом списка — на первую. */
export function useReport({ companyId, defaultFrom, defaultTo, routes }: ReportPageProps): ReportScreen {
    const { state, navigate, hrefFor } = useUrlState(readState, toSearch);
    const period = periodOf(state, { from: defaultFrom, to: defaultTo });

    const { data, loading, error, invalid, reload } = useResource<Report>(`${routes.api}${apiSearch(state, period, companyId)}`, ({ code }) => {
        // Активную компанию сменили в другой вкладке: страница перечитывается целиком.
        if (code === 'company_changed') {
            window.location.reload();

            return true;
        }
        if (code === 'page_out_of_range' && state.page > 1) {
            navigate({ ...state, page: 1 }, true);

            return true;
        }

        return false;
    });

    return {
        state,
        period,
        report: data,
        loading,
        error,
        invalidFilters: invalid,
        change: (patch) => navigate({ ...state, ...patch, page: 1 }),
        hrefWith: (patch) => hrefFor({ ...state, ...patch, page: 1 }),
        setPage: (page) => navigate({ ...state, page }),
        hrefForPage: (page) => hrefFor({ ...state, page }),
        reload,
    };
}

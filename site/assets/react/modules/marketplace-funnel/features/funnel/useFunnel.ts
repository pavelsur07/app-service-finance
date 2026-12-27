import { useResource } from '@/react/shared/lib/useResource';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import { apiSearch, readState, toSearch } from './state';
import type { FunnelState, Period } from './state';
import type { FunnelPageProps, FunnelReport } from './funnel.types';

export interface FunnelScreen {
    state: FunnelState;
    /** Период запроса: из адреса или по умолчанию. */
    period: Period;
    report: FunnelReport | null;
    loading: boolean;
    error: string | null;
    /** Сервер отверг параметры (400/422): повтор не поможет, поможет сброс. */
    invalidFilters: boolean;
    /** Новый отбор или сортировка — с первой страницы, запись в историю браузера. */
    change: (patch: Partial<FunnelState>) => void;
    /** Адрес после `change` — для ссылок (новая вкладка). */
    hrefWith: (patch: Partial<FunnelState>) => string;
    setPage: (page: number) => void;
    hrefForPage: (page: number) => string;
    reload: () => void;
}

/** Воронка продаж: состояние в адресе, данные — с API; страница за концом списка — на первую. */
export function useFunnel({ companyId, defaultFrom, defaultTo, routes }: FunnelPageProps): FunnelScreen {
    const { state, navigate, hrefFor } = useUrlState(readState, toSearch);
    const period: Period = { from: state.from || defaultFrom, to: state.to || defaultTo };

    const { data, loading, error, invalid, reload } = useResource<FunnelReport>(`${routes.api}${apiSearch(state, period, companyId)}`, ({ code }) => {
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

import { useState } from 'react';
import { useResource } from '@/react/shared/lib/useResource';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import { toggleHidden } from './columns';
import { apiSearch, loadedView, readState, toSearch, withAvailableSort } from './state';
import type { Period, ReportState } from './state';
import type { SkuEconomicsPageProps, SkuReport } from './sku-economics.types';

/** Тот же ключ, что у прежней Twig-страницы: выбор колонок переносится без потерь. */
const COLUMNS_KEY = 'marketplace-economics:hidden-columns';

function readHidden(): string[] {
    try {
        const stored: unknown = JSON.parse(localStorage.getItem(COLUMNS_KEY) ?? '[]');

        return Array.isArray(stored) ? stored.filter((id): id is string => typeof id === 'string') : [];
    } catch {
        return [];
    }
}

export interface SkuEconomicsState {
    state: ReportState;
    /** Период запроса: из адреса или по умолчанию. */
    period: Period;
    report: SkuReport | null;
    /** Вид, с которым загружен отчёт: колонки таблицы не опережают данные. */
    allocated: boolean;
    selfBuyouts: boolean;
    loading: boolean;
    error: string | null;
    /** Сервер отверг параметры (400/422): повтор не поможет, поможет сброс. */
    invalidFilters: boolean;
    /** id скрытых колонок (localStorage). */
    hidden: string[];
    /** Новый отбор или вид — с первой страницы, запись в историю браузера. */
    change: (patch: Partial<ReportState>) => void;
    /** Адрес после `change` — для ссылок (новая вкладка). */
    hrefWith: (patch: Partial<ReportState>) => string;
    setPage: (page: number) => void;
    hrefForPage: (page: number) => string;
    reload: () => void;
    toggleColumn: (id: string) => void;
}

/**
 * Отчёт «Экономика SKU»: состояние в адресе, данные — с API. Ответ устаревшего запроса
 * отбрасывается; страница за концом списка — на первую.
 */
export function useSkuEconomics({ companyId, defaultFrom, defaultTo, selfBuyoutsAllowed, routes }: SkuEconomicsPageProps): SkuEconomicsState {
    const { state: urlState, navigate, hrefFor } = useUrlState(readState, toSearch);
    // без права «Самовыкупы» сервер отдаёт только вид «как в отчёте МП» — колонки и пояснения под него
    const state = selfBuyoutsAllowed ? urlState : { ...urlState, selfBuyouts: false };
    const [hidden, setHidden] = useState(readHidden);
    const period: Period = { from: state.from || defaultFrom, to: state.to || defaultTo };
    const query = apiSearch(state, period, companyId);

    const { data, dataUrl, loading, error, invalid, reload } = useResource<SkuReport>(`${routes.api}${query}`, ({ code }) => {
        // Активную компанию сменили в другой вкладке: страница перечитывается целиком — шапка,
        // справочники и отчёт снова одной компании.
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
        ...loadedView(dataUrl, state),
        loading,
        error,
        invalidFilters: invalid,
        hidden,
        change: (patch) => navigate(withAvailableSort({ ...state, ...patch, page: 1 })),
        hrefWith: (patch) => hrefFor(withAvailableSort({ ...state, ...patch, page: 1 })),
        setPage: (page) => navigate({ ...state, page }),
        hrefForPage: (page) => hrefFor({ ...state, page }),
        reload,
        toggleColumn: (id) => {
            const next = toggleHidden(hidden, id);
            setHidden(next);
            try {
                localStorage.setItem(COLUMNS_KEY, JSON.stringify(next));
            } catch {
                // приватный режим — выбор действует до перезагрузки
            }
        },
    };
}

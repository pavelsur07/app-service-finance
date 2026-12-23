import { useEffect, useState } from 'react';
import { ApiError, apiFetch } from '@/api/client';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import { toggleHidden } from './columns';
import { apiSearch, readState, toSearch, withAvailableSort } from './state';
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
    /** Сервер отверг параметры (422): повтор не поможет, поможет сброс. */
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
    const [loaded, setLoaded] = useState<{ report: SkuReport; allocated: boolean; selfBuyouts: boolean } | null>(null);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<{ text: string; invalidFilters: boolean } | null>(null);
    const [reloadKey, setReloadKey] = useState(0);
    const [hidden, setHidden] = useState(readHidden);
    const period: Period = { from: state.from || defaultFrom, to: state.to || defaultTo };
    const query = apiSearch(state, period, companyId);

    useEffect(() => {
        const controller = new AbortController();
        setLoading(true);
        apiFetch<SkuReport>(`${routes.api}${query}`, { signal: controller.signal }).then(
            (report) => {
                setLoaded({ report, allocated: state.alloc, selfBuyouts: state.selfBuyouts });
                setError(null);
                setLoading(false);
            },
            (e: unknown) => {
                if (controller.signal.aborted) {
                    return;
                }
                // Активную компанию сменили в другой вкладке: страница перечитывается целиком — шапка,
                // справочники и отчёт снова одной компании.
                if (e instanceof ApiError && e.code === 'company_changed') {
                    window.location.reload();

                    return;
                }
                if (e instanceof ApiError && e.code === 'page_out_of_range' && state.page > 1) {
                    navigate({ ...state, page: 1 }, true);

                    return;
                }
                // Таблицу под ошибкой не показываем: она от прежнего отбора.
                setLoaded(null);
                const invalidFilters = e instanceof ApiError && e.status === 422;
                setError({
                    text: e instanceof ApiError ? e.message : 'Не удалось загрузить отчёт.',
                    invalidFilters,
                });
                setLoading(false);
            },
        );

        return () => controller.abort();
        // eslint-disable-next-line react-hooks/exhaustive-deps -- `query` несёт всё состояние, от которого зависит запрос
    }, [routes.api, query, reloadKey]);

    return {
        state,
        period,
        report: loaded?.report ?? null,
        allocated: loaded?.allocated ?? state.alloc,
        selfBuyouts: loaded?.selfBuyouts ?? state.selfBuyouts,
        loading,
        error: error?.text ?? null,
        invalidFilters: error?.invalidFilters ?? false,
        hidden,
        change: (patch) => navigate(withAvailableSort({ ...state, ...patch, page: 1 })),
        hrefWith: (patch) => hrefFor(withAvailableSort({ ...state, ...patch, page: 1 })),
        setPage: (page) => navigate({ ...state, page }),
        hrefForPage: (page) => hrefFor({ ...state, page }),
        reload: () => setReloadKey((key) => key + 1),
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

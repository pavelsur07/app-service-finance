import { useState } from 'react';
import { ApiError, apiFetch } from '@/api/client';
import { useResource } from '@/react/shared/lib/useResource';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import type { Notice } from '@/react/shared/ui/Notice';
import type { BaseMonth, FillResult, ImportPreview, MonthValues, PlanChanges, PlanPage, PlanPageProps } from './plan.types';
import { appliedText, filledText, savedText } from './planEdit';
import type { SaveDaysBody } from './planEdit';
import { apiSearch, readState, toSearch } from './state';
import type { PlanState } from './state';

export interface PlanActions {
    /** «Заполнить месяц»: отмеченные листинги или `null` — все под фильтром. */
    fill: (listingIds: string[] | null, values: MonthValues) => Promise<void>;
    saveDays: (listingId: string, monthLabel: string, body: SaveDaysBody) => Promise<void>;
    /** Факт месяца-основы: ничего не пишет. */
    baseMonth: (listingId: string, base: string) => Promise<BaseMonth>;
    /** Разобрать файл: ничего не пишет. */
    previewFile: (file: File) => Promise<ImportPreview>;
    applyFile: (preview: ImportPreview) => Promise<void>;
}

export interface PlanScreen {
    state: PlanState;
    /** Месяц запроса: из адреса или текущий. */
    month: string;
    plan: PlanPage | null;
    loading: boolean;
    error: string | null;
    /** Сервер отверг параметры (400/422): повтор не поможет, поможет сброс. */
    invalidFilters: boolean;
    notice: Notice | null;
    closeNotice: () => void;
    /** Отказ, известный до запроса. */
    refuse: (text: string) => void;
    /** Отмеченные листинги страницы; другой отбор или страница — отметки сняты. */
    selected: ReadonlySet<string>;
    select: (ids: ReadonlySet<string>) => void;
    change: (patch: Partial<PlanState>) => void;
    hrefWith: (patch: Partial<PlanState>) => string;
    setPage: (page: number) => void;
    hrefForPage: (page: number) => string;
    /** Боковая панель листинга; пустая строка — закрыть. */
    openListing: (id: string) => void;
    hrefForListing: (id: string) => string;
    reload: () => void;
    actions: PlanActions;
}

/** «План»: состояние в адресе, чтение и запись — через API модуля. */
export function usePlan({ companyId, defaultMonth, csrfToken, routes }: PlanPageProps): PlanScreen {
    const { state, navigate, hrefFor } = useUrlState(readState, toSearch);
    const month = state.month || defaultMonth;
    const search = apiSearch(state, month, companyId);
    const [notice, setNotice] = useState<Notice | null>(null);
    const [selection, setSelection] = useState<{ search: string; ids: ReadonlySet<string> }>({ search, ids: new Set() });

    const { data, loading, error, invalid, reload } = useResource<PlanPage>(`${routes.api}${search}`, ({ code }) => {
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

    const call = async <T>(request: Promise<T>): Promise<T> => {
        try {
            return await request;
        } catch (e) {
            if (e instanceof ApiError && e.code === 'company_changed') {
                window.location.reload();
            }
            throw e;
        }
    };
    const post = <T>(url: string, body: unknown): Promise<T> => call(apiFetch<T>(url, { method: 'POST', body, csrfToken }));
    const saved = (text: string): void => {
        setNotice({ variant: 'success', text });
        setSelection({ search, ids: new Set() });
        reload();
    };

    return {
        state,
        month,
        plan: data,
        loading,
        error,
        invalidFilters: invalid,
        notice,
        closeNotice: () => setNotice(null),
        refuse: (text) => setNotice({ variant: 'danger', text }),
        selected: selection.search === search ? selection.ids : new Set(),
        select: (ids) => setSelection({ search, ids }),
        change: (patch) => navigate({ ...state, ...patch, page: 1, edit: '' }),
        hrefWith: (patch) => hrefFor({ ...state, ...patch, page: 1, edit: '' }),
        setPage: (page) => navigate({ ...state, page, edit: '' }),
        hrefForPage: (page) => hrefFor({ ...state, page, edit: '' }),
        openListing: (edit) => navigate({ ...state, edit }),
        hrefForListing: (edit) => hrefFor({ ...state, edit }),
        reload,
        actions: {
            fill: async (listingIds, values) => {
                const target = listingIds === null
                    ? { all: true, channel: state.channel, q: state.q, tags: state.tags }
                    : { listing_ids: listingIds };
                saved(filledText(await post<FillResult>(routes.fill, { month, company: companyId, ...values, ...target })));
            },
            saveDays: async (listingId, monthLabel, body) => {
                saved(savedText(monthLabel, await post<PlanChanges>(`${routes.listings}/${encodeURIComponent(listingId)}/days`, body)));
            },
            baseMonth: (listingId, base) => call(apiFetch<BaseMonth>(`${routes.listings}/${encodeURIComponent(listingId)}/base?${new URLSearchParams({ month, base, company: companyId }).toString()}`)),
            previewFile: (file) => {
                const body = new FormData();
                body.append('file', file);

                return post<ImportPreview>(routes.import, body);
            },
            applyFile: async ({ rows, fingerprint }) => {
                saved(appliedText(await post<PlanChanges>(routes.apply, { rows, fingerprint })));
            },
        },
    };
}

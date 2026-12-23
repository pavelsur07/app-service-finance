import { useEffect, useReducer } from 'react';
import { ApiError } from '@/api/client';
import { fetchUnitExtended } from './unitExtended.api';
import type { UnitExtendedItem, UnitExtendedTotals, TagSummaryRow, UnallocatedCosts } from './unitExtended.types';
import { INITIAL_LOAD_STATE, unitExtendedLoadReducer } from './unitExtendedLoad';

interface UseUnitExtendedParams {
    marketplace: string;
    periodFrom: string;
    periodTo: string;
    search?: string;
    tagIds?: string[];
    tagsMatchAll?: boolean;
    withTagSummary?: boolean;
}

interface UseUnitExtendedResult {
    items: UnitExtendedItem[];
    totals: UnitExtendedTotals | null;
    unallocated: UnallocatedCosts | null;
    tagSummary: TagSummaryRow[];
    isLoading: boolean;
    isError: boolean;
    errorMessage: string | null;
}

/** Таблица страницы. Смена параметров отменяет прежний запрос; ответ отменённого не применяется. */
export function useUnitExtended(params: UseUnitExtendedParams): UseUnitExtendedResult {
    const [{ data, isLoading, error }, dispatch] = useReducer(unitExtendedLoadReducer, INITIAL_LOAD_STATE);
    const { marketplace, periodFrom, periodTo, search, tagIds, tagsMatchAll, withTagSummary } = params;

    useEffect(() => {
        if (!periodFrom || !periodTo) {
            return undefined;
        }
        const ac = new AbortController();
        dispatch({ type: 'started' });

        fetchUnitExtended(
            { marketplace, periodFrom, periodTo, tagIds: tagIds ?? [], tagsMatchAll: tagsMatchAll ?? false },
            search?.trim() ?? '',
            withTagSummary ?? false,
            ac.signal,
        )
            .then((response) => {
                if (!ac.signal.aborted) {
                    dispatch({ type: 'loaded', data: response });
                }
            })
            .catch((e: unknown) => {
                if (ac.signal.aborted) {
                    return;
                }
                dispatch({ type: 'failed', error: e instanceof ApiError ? e.message : 'Не удалось загрузить данные. Повторите попытку.' });
            });

        return () => ac.abort();
    }, [marketplace, periodFrom, periodTo, search, tagIds, tagsMatchAll, withTagSummary]);

    return {
        items: data?.items ?? [],
        totals: data?.totals ?? null,
        unallocated: data?.unallocated ?? null,
        tagSummary: data?.tagSummary ?? [],
        isLoading,
        isError: error !== null,
        errorMessage: error,
    };
}

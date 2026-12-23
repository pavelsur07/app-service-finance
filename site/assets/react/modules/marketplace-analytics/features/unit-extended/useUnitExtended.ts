import { useResource } from '@/react/shared/lib/useResource';
import type { UnitExtendedFilter } from './unitExtended.api';
import { unitExtendedUrl } from './unitExtended.api';
import type { TagSummaryRow, UnallocatedCosts, UnitExtendedItem, UnitExtendedResponse, UnitExtendedTotals } from './unitExtended.types';

interface UseUnitExtendedResult {
    items: UnitExtendedItem[];
    totals: UnitExtendedTotals | null;
    unallocated: UnallocatedCosts | null;
    tagSummary: TagSummaryRow[];
    isLoading: boolean;
    error: string | null;
    /** Сервер отклонил параметры: повтор не поможет. */
    invalid: boolean;
    reload: () => void;
}

/** Таблица страницы и свод по тегам. */
export function useUnitExtended(filter: UnitExtendedFilter, search: string, withTagSummary: boolean): UseUnitExtendedResult {
    const { data, loading, error, invalid, reload } = useResource<UnitExtendedResponse>(unitExtendedUrl(filter, search, withTagSummary));

    return {
        items: data?.items ?? [],
        totals: data?.totals ?? null,
        unallocated: data?.unallocated ?? null,
        tagSummary: data?.tagSummary ?? [],
        isLoading: loading,
        error,
        invalid,
        reload,
    };
}

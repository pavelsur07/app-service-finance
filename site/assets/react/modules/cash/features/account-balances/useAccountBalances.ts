import { API } from './accountBalances.api';
import { selection, queryFor } from './accountBalances';
import type { Selection } from './accountBalances';
import { useMemo } from 'react';
import { useResource } from '@/react/shared/lib/useResource';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import { periodSearch, readPeriod } from './accountBalances';
import type { AccountBalances, Period } from './accountBalances.types';

/** Состояние — сама строка запроса; период по умолчанию знает только страница. */
const asIs = (search: string): string => search;

export interface AccountBalancesState {
    choice: Selection;
    setChoice: (value: Selection) => void;
    today: string;
    period: Period;
    setPeriod: (period: Period) => void;
    data: AccountBalances | null;
    loading: boolean;
    error: string | null;
    reload: () => void;
}

/** Отчёт за период из адреса. */
export function useAccountBalances(defaultPeriod: Period): AccountBalancesState {
    const { state: search, navigate } = useUrlState(asIs, asIs);
    const period = useMemo(() => readPeriod(search, defaultPeriod), [search, defaultPeriod]);
    const query = periodSearch(period);
    const { data, loading, error, reload } = useResource<AccountBalances>(`${API}${query}`);

    const choice = selection(search);
    return {
        today: defaultPeriod.to,
        choice,
        setChoice: (value) => navigate(queryFor(period, value)),
        period,
        setPeriod: (next) => navigate(queryFor(next, choice)),
        data,
        loading,
        error,
        reload,
    };
}

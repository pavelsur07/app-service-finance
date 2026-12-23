import { useMemo } from 'react';
import { apiFetch } from '@/api/client';
import { useResource } from '@/react/shared/lib/useResource';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import { periodSearch, readPeriod } from './accountBalances';
import type { AccountBalances, Period } from './accountBalances.types';

const API = '/api/cash/account-balances';

/** Состояние — сама строка запроса; период по умолчанию знает только страница. */
const asIs = (search: string): string => search;

export interface AccountBalancesState {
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

    return { period, setPeriod: (next) => navigate(periodSearch(next)), data, loading, error, reload };
}

export function recalculateBalances(period: Period, csrfToken: string): Promise<void> {
    return apiFetch<void>(`${API}/recalculate`, { method: 'POST', body: period, csrfToken });
}

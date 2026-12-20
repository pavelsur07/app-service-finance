import { useEffect, useMemo, useState } from 'react';
import { ApiError, apiFetch } from '@/api/client';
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

/** Отчёт за период из адреса; ответ устаревшего запроса отбрасывается. */
export function useAccountBalances(defaultPeriod: Period): AccountBalancesState {
    const { state: search, navigate } = useUrlState(asIs, asIs);
    const period = useMemo(() => readPeriod(search, defaultPeriod), [search, defaultPeriod]);
    const query = periodSearch(period);
    const [data, setData] = useState<AccountBalances | null>(null);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);
    const [reloadKey, setReloadKey] = useState(0);

    useEffect(() => {
        const controller = new AbortController();
        setLoading(true);
        apiFetch<AccountBalances>(`${API}${query}`, { signal: controller.signal }).then(
            (loaded) => {
                setData(loaded);
                setError(null);
                setLoading(false);
            },
            (e: unknown) => {
                if (controller.signal.aborted) {
                    return;
                }
                // Таблицу под ошибкой не показываем: она от прежнего периода.
                setData(null);
                setError(e instanceof ApiError ? e.message : 'Не удалось загрузить остатки.');
                setLoading(false);
            },
        );

        return () => controller.abort();
    }, [query, reloadKey]);

    return { period, setPeriod: (next) => navigate(periodSearch(next)), data, loading, error, reload: () => setReloadKey((key) => key + 1) };
}

export function recalculateBalances(period: Period, csrfToken: string): Promise<void> {
    return apiFetch<void>(`${API}/recalculate`, { method: 'POST', body: period, csrfToken });
}

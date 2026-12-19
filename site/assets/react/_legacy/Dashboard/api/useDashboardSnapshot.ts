import { useState, useEffect, useMemo } from 'react';

export function useDashboardSnapshot(preset: string, customFrom: string, customTo: string, currency: string) {
    const [data, setData] = useState<any>(null);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);
    const [retryTick, setRetryTick] = useState(0);

    const queryString = useMemo(() => {
        const period = (customFrom && customTo)
            ? `from=${encodeURIComponent(customFrom)}&to=${encodeURIComponent(customTo)}`
            : `preset=${encodeURIComponent(preset)}`;

        return `${period}&currency=${encodeURIComponent(currency)}`;
    }, [currency, customFrom, customTo, preset]);

    useEffect(() => {
        const controller = new AbortController();
        const fetchSnapshot = async (): Promise<void> => {
            setLoading(true);
            setError(null);
            try {
                const response = await fetch(`/api/dashboard/v1/snapshot?${queryString}`, { signal: controller.signal });
                if (!response.ok) throw new Error(`HTTP ${response.status}`);
                const snapshot = await response.json();
                if (!controller.signal.aborted) setData(snapshot);
            } catch (err: any) {
                if (!controller.signal.aborted) setError(err.message || 'Ошибка загрузки');
            } finally {
                if (!controller.signal.aborted) setLoading(false);
            }
        };
        void fetchSnapshot();

        return () => controller.abort();
    }, [queryString, retryTick]);

    return { data, loading, error, retry: () => setRetryTick(t => t + 1) };
}

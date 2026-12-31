import { useEffect } from 'react';
import { useResource } from '@/react/shared/lib/useResource';
import type { TransactionPage } from './transactions.types';

export type BalanceStatuses = Record<string, { status: string; label: string; url: string; detail: string | null }>;

export function useBalanceStatuses(page: TransactionPage | null): { balance: BalanceStatuses | undefined; unavailable: boolean } {
    const ids = [...new Set(page?.items.map((row) => row.transfer_id ?? row.id))];
    const url = '/balance/sync/status?ids=' + ids.join(',');
    const { data, dataUrl, error, loading, denied, invalid, reload } = useResource<{ items: BalanceStatuses }>(url);
    const current = dataUrl === url ? data?.items : undefined;
    const visible = current && Object.keys(current).length > 0;
    const poll = ids.length > 0 && !loading && !denied && !invalid && (visible || error !== null);

    useEffect(() => {
        if (!poll) return;
        const timer = window.setInterval(() => {
            if (!document.hidden) reload();
        }, 15000);
        return () => window.clearInterval(timer);
    }, [poll, reload, url]);

    return { balance: visible && !error ? current : undefined, unavailable: !denied && error !== null };
}

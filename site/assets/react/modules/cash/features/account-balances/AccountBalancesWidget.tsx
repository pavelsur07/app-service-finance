import { useState } from 'react';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { recalcPeriod } from './accountBalances';
import type { AccountBalancesPageProps, Period } from './accountBalances.types';
import { AccountBalancesView } from './AccountBalancesView';
import { RecalcDialog } from './RecalcDialog';
import { recalculateBalances, useAccountBalances } from './useAccountBalances';

/** Остров «Остатки и счета»: период в адресе, отчёт и пересчёт остатков — через /api/cash/account-balances. */
export function AccountBalancesWidget({ csrfToken, canWrite, defaultPeriod }: AccountBalancesPageProps): JSX.Element {
    const state = useAccountBalances(defaultPeriod);
    const [dialog, setDialog] = useState<Period | null>(null);
    const [notice, setNotice] = useState<string | null>(null);
    const { data } = state;

    return (
        <>
            <AccountBalancesView
                {...state}
                canWrite={canWrite}
                notice={notice}
                onNoticeClose={() => setNotice(null)}
                onRecalc={(cover) => {
                    if (data !== null) {
                        setNotice(null);
                        setDialog(recalcPeriod(data.period, data.recalc_from, cover));
                    }
                }}
            />
            {dialog !== null && (
                <RecalcDialog
                    initial={dialog}
                    recalculate={(period) => recalculateBalances(period, csrfToken)}
                    onDone={({ from, to }) => {
                        setDialog(null);
                        setNotice(`Остатки пересчитаны: ${formatDateRu(from)} — ${formatDateRu(to)}.`);
                        state.reload();
                    }}
                    onClose={() => setDialog(null)}
                />
            )}
        </>
    );
}

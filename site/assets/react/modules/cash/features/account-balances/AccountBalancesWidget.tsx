import { useState } from 'react';
import { recalcPeriod } from './accountBalances';
import type { AccountBalancesPageProps, Period } from './accountBalances.types';
import { AccountBalancesView } from './AccountBalancesView';
import { RecalcDialog } from './RecalcDialog';
import { recalculateBalances } from './accountBalances.api';
import { useAccountBalances } from './useAccountBalances';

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
                    recalculate={(period, signal) => recalculateBalances(period, csrfToken, signal)}
                    onDone={() => {
                        setDialog(null);
                        setNotice('Остатки пересчитаны по операциям.');
                        state.reload();
                    }}
                    onClose={() => setDialog(null)}
                />
            )}
        </>
    );
}

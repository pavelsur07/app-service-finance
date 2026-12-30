import { useMemo, useState } from 'react';
import { useNextNotice } from '@/react/shared/lib/nextNotice';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { errorText } from '@/react/shared/ui/Notice';
import type { Notice } from '@/react/shared/ui/Notice';
import { money } from '../operation/money';
import type { PageProps } from '../operation/types';
import { dateTimeRu } from '../operations-pages/format';
import { PagedTable } from '../operations-pages/PagedTable';
import { PageShell } from '../operations-pages/PageShell';
import { usePagedList } from '../operations-pages/usePagedList';
import { ROUTES } from '../transactions-list/transactions.api';
import { API_URLS, transferApi } from './transfer.api';
import type { DeletedItem, DeletedList } from './transfer.api';

/** «Удалённые переводы»: перевод восстанавливается вместе с обеими операциями. */
export function DeletedPage({ csrfToken, canWrite }: PageProps): JSX.Element {
    const list = usePagedList<DeletedList>(API_URLS.deleted);
    const api = useMemo(() => transferApi(csrfToken), [csrfToken]);
    const arrived = useNextNotice();
    const [notice, setNotice] = useState<Notice | null>(arrived === null ? null : { variant: 'success', text: arrived });
    const [busy, setBusy] = useState(false);
    const restore = (item: DeletedItem): void => {
        setBusy(true);
        setNotice(null);
        api.restore(item.id).then(
            () => setNotice({ variant: 'success', text: 'Перевод восстановлен вместе с обеими операциями.' }),
            (error: unknown) => setNotice({ variant: 'danger', text: errorText(error) }),
        ).finally(() => {
            setBusy(false);
            // И после отказа: перевод могли восстановить в другой вкладке.
            list.resource.reload();
        });
    };

    return (
        <PageShell
            tab="deleted"
            title="Удалённые переводы"
            lead="Перевод восстанавливается вместе с обеими операциями: списанием и поступлением."
            actions={<a href={ROUTES.deleted} className="btn">Удалённые операции</a>}
            notice={notice}
            onNoticeClose={() => setNotice(null)}
        >
            <PagedTable
                list={list}
                loadingLabel="Загружаю удалённые переводы"
                empty="Нет удалённых переводов"
                head={() => <tr><th>Удалён</th><th>Дата перевода</th><th>Перевод</th><th><span className="visually-hidden">Действия</span></th></tr>}
                rows={(data) => data.items.map((item) => (
                    <tr key={item.id}>
                        <td className="text-nowrap">{item.deleted_at === null ? '—' : dateTimeRu(item.deleted_at)}</td>
                        <td className="text-nowrap vf-ops-date"><a href={ROUTES.transfer(item.id)}>{formatDateRu(item.occurred_at)}</a></td>
                        <td>
                            <div>{item.source.account} → {item.target.account}</div>
                            <div className="vf-ops-sub text-nowrap">{money(item.source.amount, item.source.currency)} → {money(item.target.amount, item.target.currency)}</div>
                        </td>
                        <td className="text-end text-nowrap">
                            {canWrite && <button type="button" className="btn btn-sm" disabled={busy} onClick={() => restore(item)}>Восстановить</button>}
                        </td>
                    </tr>
                ))}
            />
        </PageShell>
    );
}

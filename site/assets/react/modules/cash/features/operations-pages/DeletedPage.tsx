import { useMemo, useState } from 'react';
import { currencySymbol } from '@/react/shared/format/amount';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { Amount } from '@/react/shared/ui/Amount';
import { errorText } from '@/react/shared/ui/Notice';
import type { Notice } from '@/react/shared/ui/Notice';
import { cashApi, ROUTES } from '../transactions-list/transactions.api';
import { dateTimeRu } from './format';
import { API_URLS } from './operationsPages.api';
import type { DeletedItem, DeletedList } from './operationsPages.api';
import { PagedTable } from './PagedTable';
import { PageShell } from './PageShell';
import type { BasePageProps } from './types';
import { usePagedList } from './usePagedList';

interface RowProps {
    item: DeletedItem;
    /** Вся страница в рублях — «₽» в заголовке колонки. */
    allRub: boolean;
    canWrite: boolean;
    busy: boolean;
    onRestore: () => void;
}

function DeletedRow({ item, allRub, canWrite, busy, onRestore }: RowProps): JSX.Element {
    const inflow = item.direction === 'INFLOW';

    return (
        <tr>
            <td className="text-nowrap">{item.deleted_at === null ? '—' : dateTimeRu(item.deleted_at)}</td>
            <td className="text-nowrap vf-ops-date"><a href={ROUTES.show(item.id)}>{formatDateRu(item.occurred_at)}</a></td>
            <td className="text-end vf-ops-amount">
                <Amount value={item.amount} income={inflow} signed negate={!inflow} currency={allRub ? null : currencySymbol(item.currency)} />
            </td>
            <td>
                <div>{item.account}</div>
                <div className="vf-ops-sub">{item.categories.length === 0 ? '—' : item.categories.join(', ')}</div>
            </td>
            <td>
                <div>{item.counterparty ?? '—'}</div>
                {item.description !== null && <div className="vf-ops-sub vf-ops-clip" title={item.description}>{item.description}</div>}
            </td>
            <td className="text-end text-nowrap">
                {item.transfer_id !== null
                    ? <a href={ROUTES.transfer(item.transfer_id)} className="btn btn-sm">Открыть перевод</a>
                    : canWrite && <button type="button" className="btn btn-sm" disabled={busy} onClick={onRestore}>Восстановить</button>}
            </td>
        </tr>
    );
}

/** Вкладка «Удалённые»: восстановление на месте; ноги переводов восстанавливает сам перевод. */
export function DeletedPage({ csrfToken, canWrite }: BasePageProps): JSX.Element {
    const list = usePagedList<DeletedList>(API_URLS.deleted);
    const api = useMemo(() => cashApi(csrfToken), [csrfToken]);
    const [notice, setNotice] = useState<Notice | null>(null);
    const [busy, setBusy] = useState(false);

    const restore = (item: DeletedItem): void => {
        setBusy(true);
        setNotice(null);
        api.restore([item.id]).then(
            ({ restored }) => {
                setNotice(restored > 0
                    ? { variant: 'success', text: 'Операция восстановлена.' }
                    : { variant: 'warning', text: 'Операция уже восстановлена или недоступна.' });
                list.resource.reload();
            },
            (e: unknown) => setNotice({ variant: 'danger', text: errorText(e) }),
        ).finally(() => setBusy(false));
    };
    const allRub = (data: DeletedList): boolean => data.items.every((item) => item.currency === 'RUB');

    return (
        <PageShell
            tab="deleted"
            title="Удалённые"
            lead="Операции, удалённые из списка: их можно восстановить. Перевод восстанавливается целиком, со своей страницы."
            actions={<a href={ROUTES.deletedTransfers} className="btn">Удалённые переводы</a>}
            notice={notice}
            onNoticeClose={() => setNotice(null)}
        >
            <PagedTable
                list={list}
                loadingLabel="Загружаю удалённые операции"
                empty="Нет удалённых операций"
                head={(data) => (
                    <tr>
                        <th>Удалена</th><th>Дата операции</th><th className="text-end text-nowrap">{allRub(data) ? 'Сумма, ₽' : 'Сумма'}</th>
                        <th>Счёт / статья</th><th>Контрагент</th><th><span className="visually-hidden">Действия</span></th>
                    </tr>
                )}
                rows={(data) => data.items.map((item) => (
                    <DeletedRow key={item.id} item={item} allRub={allRub(data)} canWrite={canWrite} busy={busy} onRestore={() => restore(item)} />
                ))}
            />
        </PageShell>
    );
}

import '@/styles/components/segment-tabs.css';
import '@/styles/components/balance-totals.css';
import './accounts.css';
import { currencySymbol } from '@/react/shared/format/amount';
import { abs, formatMinor, withSymbol } from '../common/money';
import { AccountsTable } from './AccountsTable';
import type { AccountsTableProps } from './AccountsTable';
import type { AccountList, AccountsUrl, Tab } from './accounts.types';
import { TABS } from './accountsTree';
import type { Totals } from './accountsTree';

export interface AccountsViewProps extends Omit<AccountsTableProps, 'list'> {
    list: AccountList;
    url: AccountsUrl;
    onUrl: (next: Partial<AccountsUrl>) => void;
    counts: Record<Tab, number>;
    /** Счетов в текущем отборе. */
    found: number;
    totals: Totals;
    allOpen: boolean;
    onToggleAll: () => void;
}

/** Содержимое карточки «Счета учёта»: отбор, итоги сторон и дерево. */
export function AccountsView({ list, url, onUrl, counts, found, totals, allOpen, onToggleAll, ...table }: AccountsViewProps): JSX.Element {
    if (list.accounts.length === 0) {
        return (
            <div className="vf-ops-empty">
                <div className="vf-ops-empty__title">Счетов пока нет</div>
                {list.permissions.manage && <div className="vf-ops-empty__hint">Сначала нужна конечная статья баланса, затем в ней создают счёт.</div>}
            </div>
        );
    }
    const query = url.query.trim();
    const money = (value: bigint): string => withSymbol(formatMinor(value, list.digits), currencySymbol(list.currency));

    return (
        <>
            <div className="vf-cat-bar">
                <div className="input-icon vf-cat-search">
                    <span className="input-icon-addon"><i className="ti ti-search" aria-hidden="true" /></span>
                    <input type="search" className="form-control" placeholder="Счёт, статья или код" aria-label="Найти счёт" value={url.query} onChange={(e) => onUrl({ query: e.target.value })} />
                </div>
                <div className="vf-seg vf-dl-tabs" role="group" aria-label="Какие счета показать">
                    {TABS.map((tab) => (
                        <button key={tab.id} type="button" className={tab.id === url.tab ? 'active' : undefined} aria-pressed={tab.id === url.tab} onClick={() => onUrl({ tab: tab.id })}>
                            {tab.label}<span className="vf-dl-n">{counts[tab.id]}</span>
                        </button>
                    ))}
                </div>
                <button type="button" className="btn" disabled={table.unfolded || !table.rows.some((row) => row.childCount > 0)} onClick={onToggleAll}>
                    <i className={`ti ${allOpen ? 'ti-chevrons-up' : 'ti-chevrons-down'} me-1`} aria-hidden="true" />{allOpen ? 'Свернуть все' : 'Развернуть все'}
                </button>
                <span className="vf-cat-total" role="status">{`${query === '' ? 'Счетов' : 'Найдено'}: ${found}`}</span>
            </div>
            <div className="vf-ac-eq">
                <dl>
                    <div><dt>Актив</dt><dd>{money(totals.asset)}</dd></div>
                    <div><dt>Пассив</dt><dd>{money(totals.passive)}</dd></div>
                </dl>
                {totals.difference === 0n
                    ? <div className="vf-ac-eq__st"><i className="ti ti-circle-check" aria-hidden="true" />Актив и пассив равны</div>
                    : <div className="vf-ac-eq__st is-bad"><i className="ti ti-alert-circle" aria-hidden="true" />Расхождение {money(abs(totals.difference))}</div>}
            </div>
            {table.rows.length > 0 ? <AccountsTable list={list} {...table} /> : (
                <div className="vf-cat-none">
                    {query !== '' ? <>По запросу «{query}» ничего не найдено. <button type="button" className="btn btn-link p-0" onClick={() => onUrl({ query: '' })}>Сбросить поиск</button></>
                        : <>Здесь пока нет счетов. {url.tab !== 'active' && <button type="button" className="btn btn-link p-0" onClick={() => onUrl({ tab: 'active' })}>Показать действующие</button>}</>}
                </div>
            )}
            <div className="vf-cat-legend"><span><i className="ti ti-info-circle" aria-hidden="true" />Без пометки <b>минус разрешён</b> документ, который уводит остаток ниже нуля, не проведётся</span></div>
        </>
    );
}

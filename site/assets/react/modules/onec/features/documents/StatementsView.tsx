import { operationsHref, settingsHref } from './address';
import type { Statement, StatementAccount, StatementPage } from './documents.types';
import { LoadState, Money, periodText } from './parts';

export interface StatementsViewProps {
    connectionId: string;
    data: StatementPage | null;
    loading: boolean;
    error: string | null;
    onRetry: (() => void) | null;
}

/** Последние выгрузки выписок: результат загрузки и сверка остатков 1С с ДДС. */
export function StatementsView({ connectionId, data, loading, error, onRetry }: StatementsViewProps): JSX.Element {
    const items = data?.items ?? [];

    return (
        <>
            <LoadState loading={loading} empty={data === null} error={error} onRetry={onRetry} />
            {data !== null && items.length === 0 && (
                <div className="vf-ops-empty">
                    <div className="vf-ops-empty__title">Выписок пока нет</div>
                    <div className="vf-ops-empty__hint">Проверьте привязки счетов в настройках и запустите выгрузку в 1С.</div>
                    <a href={settingsHref(connectionId)} className="btn btn-sm">Открыть настройки</a>
                </div>
            )}
            {items.length > 0 && (
                <p className="px-3 text-secondary">Остатки на начало и конец периода при загрузке. Разница — остаток в 1С за вычетом остатка в ДДС.</p>
            )}
            {items.map((item) => (
                <section key={item.package_id} aria-label={`Выписка за ${periodText({ from: item.period_from, to: item.period_to })}`}>
                    <div className="vf-ops-bar">
                        <strong>{periodText({ from: item.period_from, to: item.period_to })}</strong>
                        <Result item={item} />
                    </div>
                    {item.accounts.length > 0 && <Accounts item={item} />}
                </section>
            ))}
        </>
    );
}

function Result({ item: { state, error, result } }: { item: Statement }): JSX.Element {
    if (state === 'failed') {
        return <span className="text-danger">{error}</span>;
    }
    if (result === null) {
        return <span>{state === 'receiving' ? 'Ждём остальные части' : 'Результата обработки пока нет'}</span>;
    }

    return (
        <>
            <span>Создано {result.created}, повторов {result.duplicates}, пропущено {result.skipped}, без привязки {result.unlinked}</span>
            <span className={result.errors > 0 ? 'text-danger' : undefined}>Ошибок {result.errors}</span>
        </>
    );
}

function Accounts({ item }: { item: Statement }): JSX.Element {
    return (
        <div className="table-responsive">
            <table className="table card-table table-vcenter vf-ops-table">
                <thead>
                    <tr>
                        <th>Счёт</th>
                        <th className="text-end">1С</th>
                        <th className="text-end">ДДС</th>
                        <th className="text-end">Разница</th>
                        <th>Операции</th>
                    </tr>
                </thead>
                <tbody>
                    {item.accounts.map((account) => (
                        <tr key={account.id}>
                            <td>
                                <div className="vf-ops-strong">{account.number ?? account.id}</div>
                                {account.currency !== null && <div className="vf-ops-sub">{account.currency}</div>}
                            </td>
                            <td className="text-end text-nowrap"><Range from={account.onec_opening} to={account.onec_closing} />
                                {account.onec_incoming != null && <div className="small">+ <Money value={account.onec_incoming} /> − <Money value={account.onec_outgoing ?? null} /></div>}</td>
                            <td className="text-end text-nowrap"><Range from={account.dds_opening} to={account.dds_closing} />
                                {account.dds_incoming != null && <div className="small">+ <Money value={account.dds_incoming} /> − <Money value={account.dds_outgoing ?? null} /></div>}</td>
                            <td className="text-end text-nowrap"><Range from={account.delta_opening} to={account.delta_closing} /></td>
                            <td><Operations account={account} from={item.period_from} to={item.period_to} /></td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

function Range({ from, to }: { from: string | null; to: string | null }): JSX.Element {
    return <><Money value={from} /> → <Money value={to} /></>;
}

function Operations({ account, from, to }: { account: StatementAccount; from: string; to: string }): JSX.Element {
    if (account.money_account_id !== null) {
        return <a href={operationsHref(account.money_account_id, from, to)}>Операции ДДС</a>;
    }

    return account.reconciled ? <span className="vf-ops-badge-warn">Без привязки</span> : <span className="text-secondary">—</span>;
}

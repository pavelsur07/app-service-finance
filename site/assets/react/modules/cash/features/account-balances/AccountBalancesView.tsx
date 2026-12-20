import { Amount } from '@/react/shared/ui/Amount';
import { currencySymbol } from '@/react/shared/format/amount';
import { pluralRu } from '@/react/shared/format/plural';
import { PeriodFilter } from '@/react/shared/period/PeriodFilter';
import { gapNote, operationsHref } from './accountBalances';
import type { AccountGap, CurrencyBalances, Period } from './accountBalances.types';
import type { AccountBalancesState } from './useAccountBalances';

export interface AccountBalancesViewProps extends AccountBalancesState {
    canWrite: boolean;
    /** Итог пересчёта. */
    notice: string | null;
    onNoticeClose: () => void;
    /** `cover` — из строки с расхождением: пересчёт накрывает период отчёта. */
    onRecalc: (cover: boolean) => void;
}

/** Экран «Остатки и счета»: период, остатки и обороты счетов по валютам. Только пропсы. */
export function AccountBalancesView(props: AccountBalancesViewProps): JSX.Element {
    const { period, data, loading, error, notice } = props;
    const currencies = data?.currencies ?? [];
    const count = currencies.reduce((sum, group) => sum + group.accounts.length, 0);

    return (
        <>
            <div className="vf-ops-head">
                <div className="vf-ops-head__title">
                    <nav aria-label="Путь">
                        <ol className="breadcrumb">
                            <li className="breadcrumb-item">Деньги</li>
                            <li className="breadcrumb-item active" aria-current="page">Остатки и счета</li>
                        </ol>
                    </nav>
                    <h1>Остатки и счета</h1>
                    <p className="vf-ops-head__lead">Сколько денег было на счетах в начале и в конце периода и что изменилось между ними.</p>
                </div>
                {props.canWrite && (
                    <div className="btn-list d-print-none">
                        <button type="button" className="btn" disabled={data === null} onClick={() => props.onRecalc(false)}>
                            <i className="ti ti-reload me-1" aria-hidden="true" />
                            Пересчёт
                        </button>
                    </div>
                )}
            </div>

            {notice !== null && (
                <div className="alert alert-success alert-dismissible mb-3" role="status">
                    <span>{notice}</span>
                    <button type="button" className="btn-close" aria-label="Закрыть" onClick={props.onNoticeClose} />
                </div>
            )}

            <div className="card cashflow-ops vf-ops mb-4">
                <div className="vf-ops-filterbar">
                    <div className="vf-ops-filterbar__row">
                        <PeriodFilter from={period.from} to={period.to} onChange={(from, to) => props.setPeriod({ from, to })} />
                    </div>
                </div>

                {count > 0 && (
                    <div className="vf-ops-bar" role="status" aria-live="polite">
                        {count} {pluralRu(count, ['счёт', 'счёта', 'счетов'])}
                        <span className="vf-ops-totals">
                            {currencies.map(({ currency, total }) => (
                                <span className="vf-ops-total" key={currency}>На конец <Amount value={total.closing} currency={currencySymbol(currency)} /></span>
                            ))}
                        </span>
                    </div>
                )}

                {error !== null && (
                    <div className="alert alert-danger m-3 d-flex align-items-center justify-content-between gap-2" role="alert">
                        <span>{error}</span>
                        <button type="button" className="btn btn-sm" disabled={loading} onClick={props.reload}>Повторить</button>
                    </div>
                )}

                {data === null && error === null && <div className="vf-ops-empty" role="status">Загрузка…</div>}

                {data !== null && count === 0 && (
                    <div className="vf-ops-empty">
                        <div className="vf-ops-empty__title">Нет активных счетов</div>
                        <div className="vf-ops-empty__hint">Добавьте счёт или кассу, чтобы видеть остатки.</div>
                    </div>
                )}

                {data !== null && count > 0 && (
                    <div className={loading ? 'table-responsive opacity-50' : 'table-responsive'} aria-busy={loading}>
                        <table className="table card-table table-vcenter vf-ops-table">
                            <thead className="sticky-top">
                                <tr>
                                    <th>Счёт</th>
                                    <th className="text-end text-nowrap">На начало</th>
                                    <th className="text-end text-nowrap">Поступление</th>
                                    <th className="text-end text-nowrap">Расход</th>
                                    <th className="text-end text-nowrap">На конец</th>
                                </tr>
                            </thead>
                            {currencies.map((group) => (
                                <CurrencyRows key={group.currency} group={group} period={data.period} canWrite={props.canWrite} onFix={() => props.onRecalc(true)} />
                            ))}
                        </table>
                    </div>
                )}
            </div>
        </>
    );
}

interface CurrencyRowsProps {
    group: CurrencyBalances;
    /** Период загруженных данных, а не выбранный: ссылки ведут к тем же цифрам. */
    period: Period;
    canWrite: boolean;
    onFix: () => void;
}

function CurrencyRows({ group: { currency, total, accounts }, period, canWrite, onFix }: CurrencyRowsProps): JSX.Element {
    return (
        <tbody>
            <tr className="table-light fw-semibold">
                <th scope="rowgroup" className="text-nowrap">Всего, {currencySymbol(currency)}</th>
                <AmountCells sums={total} />
            </tr>
            {accounts.map((account) => (
                <tr key={account.id}>
                    <td>
                        <a className="vf-ops-strong" href={operationsHref(account.id, period)} title="Операции счёта за этот период">{account.name}</a>
                        <div className="vf-ops-sub">{account.type_label}</div>
                        {account.gap !== null && <Gap gap={account.gap} currency={currency} canWrite={canWrite} onFix={onFix} />}
                    </td>
                    <AmountCells sums={account} />
                </tr>
            ))}
        </tbody>
    );
}

interface AmountCellsProps {
    sums: CurrencyBalances['total'];
}

function AmountCells({ sums }: AmountCellsProps): JSX.Element {
    return (
        <>
            <td className="text-end text-nowrap"><Amount value={sums.opening} /></td>
            <td className="text-end text-nowrap"><Amount value={sums.inflow} income /></td>
            <td className="text-end text-nowrap"><Amount value={sums.outflow} /></td>
            <td className="text-end text-nowrap fw-semibold"><Amount value={sums.closing} /></td>
        </>
    );
}

interface GapProps {
    gap: AccountGap;
    currency: string;
    canWrite: boolean;
    onFix: () => void;
}

function Gap({ gap, currency, canWrite, onFix }: GapProps): JSX.Element {
    const { text, recalculable } = gapNote(gap, currency);
    if (!recalculable) {
        return <div className="vf-ops-sub">{text}</div>;
    }

    return (
        <div className="d-flex flex-wrap align-items-center gap-2 mt-1">
            <span className="vf-ops-badge-warn">{text}</span>
            {canWrite && <button type="button" className="btn btn-link btn-sm p-0" onClick={onFix}>Пересчитать</button>}
        </div>
    );
}

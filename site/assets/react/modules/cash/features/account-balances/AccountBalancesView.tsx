import { Fragment, useState } from 'react';
import { PageHeader } from '@/react/shared/ui/PageHeader';
import { EmptyState, LoadingState } from '@/react/shared/ui/EmptyState';
import { Amount } from '@/react/shared/ui/Amount';
import { DropdownMenu } from '@/react/shared/ui/DropdownMenu';
import { NoticeBar } from '@/react/shared/ui/Notice';
import { currencySymbol } from '@/react/shared/format/amount';
import { pluralRu } from '@/react/shared/format/plural';
import { PeriodFilter } from '@/react/shared/period/PeriodFilter';
import { buildPeriodPresets, formatDateRu } from '@/react/shared/period/periodPresets';
import { gapNote, operationsHref, presets, periodSearch } from './accountBalances';
import { accountsPage, exportUrl } from './accountBalances.api';
import type { AccountRow, CurrencyBalances, Period } from './accountBalances.types';
import type { AccountBalancesState } from './useAccountBalances';
import { AccountPanel } from './AccountPanel';

export interface AccountBalancesViewProps extends AccountBalancesState {
    canWrite: boolean;
    notice: string | null;
    onNoticeClose: () => void;
    onRecalc: (cover: boolean) => void;
}

export function AccountBalancesView(props: AccountBalancesViewProps): JSX.Element {
    const { period, data, loading, error, notice, choice, setChoice, today, canWrite } = props;
    const currencies = data?.currencies ?? [];
    const group = currencies.find((g) => g.currency === choice.currency) ?? currencies[0];
    const buttons = presets(today);
    const active = buttons.find((b) => b.from === period.from && b.to === period.to);
    return (
        <>
            <PageHeader
                breadcrumbs={['Деньги', 'Остатки и счета']}
                title="Остатки и счета"
                lead="Сколько денег было на счетах в начале и в конце периода и что изменилось между ними."
            >
                {data && group && !loading && (
                    <a href={exportUrl(periodSearch(data.period))} className="btn">
                        <i className="ti ti-download me-1" aria-hidden="true" />
                        Выгрузить в Excel
                    </a>
                )}
                <DropdownMenu label="⋯" ariaLabel="Действия отчёта" buttonClassName="btn btn-icon">
                    {(close) => (
                        <>
                            {canWrite && (
                                <button
                                    className="dropdown-item"
                                    role="menuitem"
                                    disabled={!data || loading}
                                    onClick={() => {
                                        close();
                                        props.onRecalc(false);
                                    }}
                                >
                                    Пересчитать остатки
                                </button>
                            )}
                            <a className="dropdown-item" role="menuitem" href={accountsPage}>
                                {canWrite ? 'Настроить счета' : 'Счета и кассы'}
                            </a>
                        </>
                    )}
                </DropdownMenu>
            </PageHeader>
            <NoticeBar notice={notice ? { text: notice, variant: 'success' } : null} onClose={props.onNoticeClose} />
            <div className="card vf-cx-report-bar">
                <div className="btn-group vf-cx-report-seg" role="group" aria-label="Период">
                    {buttons.map((b) => (
                        <button
                            key={b.label}
                            className={'btn btn-sm' + (b === active ? ' active' : '')}
                            aria-pressed={b === active}
                            onClick={() => props.setPeriod(b)}
                        >
                            {b.label}
                        </button>
                    ))}
                </div>
                <PeriodFilter
                    from={period.from}
                    to={period.to}
                    presets={buildPeriodPresets(new Date(today + 'T12:00:00'))}
                    onChange={(from, to) => props.setPeriod({ from, to })}
                />
                <span className="vf-cx-s">
                    {formatDateRu(period.from)} — {formatDateRu(period.to)}
                </span>
                {currencies.length > 1 && (
                    <div className="btn-group vf-cx-report-seg" role="group" aria-label="Валюта">
                        {currencies.map((g) => (
                            <button
                                key={g.currency}
                                className={'btn btn-sm' + (g === group ? ' active' : '')}
                                aria-pressed={g === group}
                                onClick={() => setChoice({ ...choice, currency: g.currency })}
                            >
                                {g.currency}
                            </button>
                        ))}
                    </div>
                )}
            </div>
            {error && (
                <div className="alert alert-danger" role="alert">
                    {error}
                    <button className="btn btn-sm ms-auto" onClick={props.reload}>
                        Повторить
                    </button>
                </div>
            )}
            {!data && !error && <LoadingState />}
            {data && !group && (
                <div className="card">
                    <EmptyState title="Нет активных счетов" hint="Добавьте счёт или кассу, чтобы видеть остатки.">
                        {canWrite && (
                            <a href={accountsPage + 'new'} className="btn btn-primary">
                                Добавить счёт
                            </a>
                        )}
                    </EmptyState>
                </div>
            )}
            {data && group && (
                <Report
                    key={group.currency + periodSearch(data.period)}
                    group={group}
                    period={data.period}
                    canWrite={canWrite}
                    show={choice.show}
                    toggle={() => setChoice({ ...choice, show: !choice.show })}
                    fix={() => props.onRecalc(true)}
                    loading={loading}
                />
            )}
        </>
    );
}

const columns = { opening: 'На начало', inflow: 'Поступило', outflow: 'Списано', closing: 'На конец', change: 'Изменение' };
const keys = ['opening', 'inflow', 'outflow', 'closing', 'change'] as const;
type Key = (typeof keys)[number];
const titles: Record<string, string> = {
    bank: 'Банковские счета',
    cash: 'Кассы',
    ewallet: 'Электронные кошельки',
    crypto_wallet: 'Криптокошельки',
};
interface ReportProps {
    group: CurrencyBalances;
    period: Period;
    canWrite: boolean;
    show: boolean;
    toggle: () => void;
    fix: () => void;
    loading: boolean;
}
function Report({ group, period, canWrite, show, toggle, fix, loading }: ReportProps): JSX.Element {
    const [selected, select] = useState<AccountRow | null>(null);
    const [collapsed, setCollapsed] = useState<string[]>([]);
    const { accounts, total, currency } = group;
    const symbol = currencySymbol(currency);
    const hidden = accounts.filter((a) => a.empty).length;
    const visible = accounts.filter((a) => show || !a.empty);
    const groups = [...new Set(visible.map((a) => a.type))].map((type) => {
        const rows = visible.filter((a) => a.type === type),
            open = !collapsed.includes(type);
        return {
            type,
            rows,
            open,
            header: (
                <button
                    className="vf-cx-report-grp__btn"
                    aria-expanded={open}
                    onClick={() => setCollapsed(open ? [...collapsed, type] : collapsed.filter((t) => t !== type))}
                >
                    <i className={'ti ti-chevron-' + (open ? 'down' : 'right')} aria-hidden="true" />
                    <b>{titles[type]}</b>
                    <span>{rows.length}</span>
                    <span className="vf-cx-report-grp__sum">
                        На конец <Amount value={group.closing_by_type[type] ?? '0.00'} currency={symbol} />
                    </span>
                </button>
            ),
        };
    });
    const issues = accounts.flatMap((a) => {
        const gap = a.gap ? gapNote(a.gap, currency) : null;
        const notes = [
            a.gap?.reason !== 'initial_balance' && gap?.text,
            !a.closed && a.below_minimum && 'Остаток ниже неснижаемого',
            a.stale && 'Нет операций больше 7 дней',
            a.closed_balance && 'Закрытый счёт с остатком',
        ].filter(Boolean);
        if (!notes.length) return [];
        return [
            <li key={a.id} className={'vf-cx-report-issue ' + (gap?.recalculable ? 'is-danger' : 'is-warn')}>
                <i className="ti ti-alert-circle" aria-hidden="true" />
                <div>
                    <b>{a.name}</b>
                    <span>{notes.join(' · ')}</span>
                </div>
                <div className="vf-cx-report-issue__act">
                    <a href={operationsHref(a.id, period)}>Операции счёта</a>
                    {canWrite && gap?.recalculable && (
                        <button className="btn btn-sm" onClick={fix}>
                            Пересчитать
                        </button>
                    )}
                </div>
            </li>,
        ];
    });
    const money = (a: Pick<AccountRow, Key>, k: Key): JSX.Element => <Amount value={a[k]} income={k === 'inflow'} />;
    const cells = (a: AccountRow | CurrencyBalances['total']): JSX.Element[] =>
        keys.map((k) => {
            const transfer = k === 'inflow' ? a.transfer_inflow : k === 'outflow' ? a.transfer_outflow : null;
            return (
                <td key={k} className="text-end">
                    {money(a, k)}
                    {transfer && transfer !== '0.00' && (
                        <div className="vf-cx-report-note">
                            {'id' in a ? 'в т. ч. ' : 'отдельно '}переводы <Amount value={transfer} />
                        </div>
                    )}
                    {k === 'closing' && 'id' in a && a.minimum_safe_balance !== '0.00' && (
                        <div className={'vf-cx-report-safe' + (a.below_minimum ? ' is-low' : '')}>
                            не ниже <Amount value={a.minimum_safe_balance} />
                        </div>
                    )}
                </td>
            );
        });
    const info = (a: AccountRow): string =>
        [
            a.closed ? 'Закрыт' : a.type_label,
            a.last_digits ? '••' + a.last_digits : null,
            a.last_operation_date ? 'Последняя операция ' + formatDateRu(a.last_operation_date) : 'Операций не было',
        ]
            .filter(Boolean)
            .join(' · ');
    return (
        <div ref={(node) => node?.toggleAttribute('inert', loading)} aria-busy={loading} className={loading ? 'opacity-50' : ''}>
            {issues.length > 0 && (
                <section className="card vf-cx-report-issues">
                    <h2>Требует внимания</h2>
                    <ul>{issues}</ul>
                </section>
            )}
            <dl className="card vf-cx-report-kpi">
                {keys.map((k) => (
                    <div key={k}>
                        <dt>{columns[k]}</dt>
                        <dd>
                            <Amount value={total[k]} currency={symbol} income={k === 'inflow'} />
                        </dd>
                        <dd className="vf-cx-report-kpi__sub">
                            {k === 'opening'
                                ? formatDateRu(period.from)
                                : k === 'closing'
                                  ? formatDateRu(period.to)
                                  : k === 'change'
                                    ? 'за период'
                                    : 'без переводов между счетами'}
                        </dd>
                    </div>
                ))}
            </dl>
            <div className="card">
                <div className="vf-cx-bar">
                    <b>
                        {accounts.length} {pluralRu(accounts.length, ['счёт', 'счёта', 'счетов'])}
                    </b>
                    <span className="is-end">Суммы в {symbol}</span>
                </div>
                <div className="table-responsive vf-cx-report-table-wrap">
                    <table className="table card-table table-vcenter vf-ops-table vf-cx-report-table">
                        <thead>
                            <tr>
                                <th>Счёт</th>
                                {keys.map((k) => (
                                    <th key={k} className="text-end">
                                        {columns[k]}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        {groups.map(({ type, rows, open, header }) => {
                            return (
                                <tbody key={type}>
                                    <tr className="vf-cx-report-grp">
                                        <td colSpan={6}>{header}</td>
                                    </tr>
                                    {open &&
                                        rows.map((a) => (
                                            <tr key={a.id} className={'vf-cx-report-row' + (a.closed ? ' is-closed' : '')}>
                                                <td>
                                                    <button className="vf-cx-report-name" onClick={() => select(a)}>
                                                        {a.name}
                                                    </button>
                                                    <div className="vf-cx-report-note">{info(a)}</div>
                                                    {a.gap && <span className="vf-ops-badge-warn">{gapNote(a.gap, currency).text}</span>}
                                                </td>
                                                {cells(a)}
                                            </tr>
                                        ))}
                                </tbody>
                            );
                        })}
                        <tfoot>
                            <tr className="vf-cx-report-total">
                                <th scope="row">Итого, {symbol}</th>
                                {cells(total)}
                            </tr>
                        </tfoot>
                    </table>
                </div>
                <ul className="vf-cx-report-cards">
                    {groups.map(({ type, rows, open, header }) => (
                        <Fragment key={type}>
                            <li>{header}</li>
                            {open &&
                                rows.map((a) => (
                                    <li key={a.id}>
                                        <button className="vf-cx-report-card" onClick={() => select(a)}>
                                            <span className="vf-cx-report-card__top">
                                                <b>{a.name}</b>
                                                <Amount value={a.closing} currency={symbol} />
                                            </span>
                                            <span className="vf-cx-report-card__sub">{info(a)}</span>
                                            {a.gap && <span className="vf-cx-report-card__sub">{gapNote(a.gap, currency).text}</span>}
                                            {keys
                                                .filter((k) => k !== 'closing')
                                                .map((k) => (
                                                    <span className="vf-cx-report-card__row" key={k}>
                                                        <span>{columns[k]}</span>
                                                        {money(a, k)}
                                                    </span>
                                                ))}
                                        </button>
                                    </li>
                                ))}
                        </Fragment>
                    ))}
                </ul>
                <div className="vf-cx-report-tfoot">
                    {hidden > 0 && (
                        <span>
                            Без остатка и движений — {hidden}.{' '}
                            <button className="btn btn-link p-0" onClick={toggle}>
                                {show ? 'Скрыть' : 'Показать'}
                            </button>
                        </span>
                    )}
                    <span>В строках счетов переводы между своими счетами входят в обороты. В итогах они показаны отдельно.</span>
                    <span>
                        Входящие переводы <Amount value={total.transfer_inflow} currency={symbol} /> · Исходящие переводы{' '}
                        <Amount value={total.transfer_outflow} currency={symbol} />
                    </span>
                    {total.difference !== '0.00' && (
                        <span>
                            Расхождение с учётом переводов <Amount value={total.difference} currency={symbol} />
                        </span>
                    )}
                </div>
            </div>
            {selected && (
                <AccountPanel account={selected} currency={currency} period={period} onClose={() => select(null)} canWrite={canWrite} />
            )}
        </div>
    );
}

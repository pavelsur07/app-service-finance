import { Fragment } from 'react';
import { createPortal } from 'react-dom';
import { useResource } from '@/react/shared/lib/useResource';
import { useDialog } from '@/react/shared/ui/useDialog';
import { BlockSkeleton, LoadState } from '@/react/shared/ui/LoadState';
import { Amount } from '@/react/shared/ui/Amount';
import { currencySymbol } from '@/react/shared/format/amount';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { accountsPage, balancesPage, dailyUrl } from './accountBalances.api';
import { gapNote, operationsHref, periodSearch, series } from './accountBalances';
import type { AccountRow, Daily, Period } from './accountBalances.types';

interface Props {
    account: AccountRow;
    currency: string;
    period: Period;
    canWrite: boolean;
    onClose: () => void;
}

export function AccountPanel({ account, currency, period, canWrite, onClose }: Props): JSX.Element {
    const ref = useDialog(onClose);
    const resource = useResource<Daily>(dailyUrl(account.id, periodSearch(period)));
    const money = (value: string): JSX.Element => <Amount value={value} currency={currencySymbol(currency)} />;
    return createPortal(
        <>
            <div aria-hidden="true" className="offcanvas-backdrop fade show" onMouseDown={onClose} />
            <div
                ref={ref}
                tabIndex={-1}
                role="dialog"
                aria-modal="true"
                aria-labelledby="account-title"
                className="offcanvas offcanvas-end show vf-cx-report-panel"
            >
                <div className="offcanvas-header">
                    <h2 className="offcanvas-title text-break" id="account-title">
                        {account.name}
                    </h2>
                    <button className="btn-close" aria-label="Закрыть" data-autofocus onClick={onClose} />
                </div>
                <div className="offcanvas-body">
                    <div>
                        {account.type_label}
                        {account.closed ? ' · Закрыт' : ''}
                    </div>
                    <div>
                        На {formatDateRu(period.to)} <strong>{money(account.closing)}</strong>
                    </div>
                    {account.minimum_safe_balance !== '0.00' && (
                        <div>
                            Не ниже {money(account.minimum_safe_balance)}
                            {account.below_minimum ? ' · ниже минимума' : ''}
                        </div>
                    )}
                    {account.gap && <p>{gapNote(account.gap, currency).text}</p>}
                    <LoadState
                        resource={resource}
                        skeleton={<BlockSkeleton label="Загружаю остатки" />}
                        resetHref={balancesPage}
                        notFound={{ href: balancesPage, label: 'К отчёту' }}
                    >
                        {(data) => {
                            const chart = series(data.days, account.minimum_safe_balance);
                            return (
                                <>
                                    {chart ? (
                                        <figure className="vf-cx-report-chart">
                                            <span className="vf-cx-report-spark w-100">
                                                <svg viewBox="0 0 380 120" aria-hidden="true">
                                                    {chart.safe !== null && (
                                                        <line
                                                            className="vf-cx-report-spark__safe"
                                                            x1="0"
                                                            x2="380"
                                                            y1={chart.safe}
                                                            y2={chart.safe}
                                                        />
                                                    )}
                                                    <path d={chart.path} />
                                                    <circle cx={chart.minX} cy={chart.minY} r="3" />
                                                </svg>
                                            </span>
                                            <figcaption>
                                                <span>
                                                    Минимум {formatDateRu(chart.min.date)} {money(chart.min.closing)}
                                                </span>
                                                <span>
                                                    Максимум {formatDateRu(chart.max.date)} {money(chart.max.closing)}
                                                </span>
                                            </figcaption>
                                        </figure>
                                    ) : (
                                        <p>Нет дневных остатков</p>
                                    )}
                                    <dl className="vf-cx-report-dl">
                                        <dt>На {formatDateRu(period.from)}</dt>
                                        <dd>{money(account.opening)}</dd>
                                        <dt>Поступило</dt>
                                        <dd>{money(account.inflow)}</dd>
                                        <dt>Из них переводы</dt>
                                        <dd>{money(account.transfer_inflow)}</dd>
                                        <dt>Списано</dt>
                                        <dd>{money(account.outflow)}</dd>
                                        <dt>Из них переводы</dt>
                                        <dd>{money(account.transfer_outflow)}</dd>
                                        <dt>Последняя операция</dt>
                                        <dd>
                                            {account.last_operation_date ? formatDateRu(account.last_operation_date) : 'Операций не было'}
                                        </dd>
                                        {Object.entries(data.details).map(([label, value]) => (
                                            <Fragment key={label}>
                                                <dt>{label}</dt>
                                                <dd>{value}</dd>
                                            </Fragment>
                                        ))}
                                    </dl>
                                </>
                            );
                        }}
                    </LoadState>
                </div>
                <div className="vf-cx-report-foot">
                    <a className="btn btn-primary" href={operationsHref(account.id, period)}>
                        Операции счёта
                    </a>
                    {canWrite && !account.closed && (
                        <a className="btn" href={accountsPage + account.id + '/edit'}>
                            Изменить счёт
                        </a>
                    )}
                </div>
            </div>
        </>,
        document.body,
    );
}

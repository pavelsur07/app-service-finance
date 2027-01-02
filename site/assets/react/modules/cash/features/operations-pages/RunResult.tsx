import { useState } from 'react';
import { currencySymbol, formatDecimal } from '@/react/shared/format/amount';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { navClick } from '@/react/shared/lib/navClick';
import { Pagination } from '@/react/shared/ui/Pagination';
import { formatNumber, periodText } from '../auto-rules/common/format';
import { ROUTES } from '../transactions-list/transactions.api';
import type { AutoRuleRun, AutoRuleRunItem } from './operationsPages.api';
import { directionLabel, fieldLabel, reasonLabel, resultLabel } from './runLabels';

function ItemRow({ item }: { item: AutoRuleRunItem }): JSX.Element {
    return (
        <tr>
            <td className="vf-ops-date"><a href={ROUTES.show(item.transaction_id)}>{formatDateRu(item.occurred_at)}</a></td>
            <td className="text-end text-nowrap">{formatDecimal(item.amount, 2)} {currencySymbol(item.currency)}</td>
            <td>
                {item.changes.map((change) => (
                    <div key={change.field}>
                        <div>{fieldLabel(change.field)} · {change.before ?? 'Не задано'} → {change.after ?? 'Не задано'}</div>
                        <div className="vf-ops-sub text-break">{change.rule} · версия {change.revision}</div>
                    </div>
                ))}
                {item.issues.map((issue) => <div key={issue}>{issue}</div>)}
                {item.reasons.map((reason) => <div key={reason} className="vf-ops-sub">{reasonLabel(reason)}</div>)}
            </td>
            <td>{resultLabel(item.result)}</td>
        </tr>
    );
}

type Total = AutoRuleRun['totals'][number] & { reason?: string };

function TotalsTable({ rows }: { rows: readonly Total[] }): JSX.Element {
    const byReason = rows.some((row) => row.reason !== undefined);

    return (
        <div className="table-responsive mb-3">
            <table className="table table-sm">
                <thead><tr>{byReason && <th>Причина</th>}<th>Валюта</th><th>Направление</th><th className="text-end">Операции</th><th className="text-end">Сумма операций</th></tr></thead>
                <tbody>
                    {rows.map((row) => (
                        <tr key={`${row.reason ?? ''}/${row.currency}/${row.direction}`}>
                            {row.reason !== undefined && <td>{reasonLabel(row.reason)}</td>}
                            <td>{row.currency}</td>
                            <td>{directionLabel(row.direction)}</td>
                            <td className="text-end">{formatNumber(row.count)}</td>
                            <td className="text-end text-nowrap">{formatDecimal(row.amount, 2)}</td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

export interface RunResultProps {
    run: AutoRuleRun;
    busy: boolean;
    onConfirm: (confirmReplace: boolean) => void;
    onReload: () => void;
    editHref: string;
    onEdit: () => void;
    pageHref: (page: number) => string;
    onPage: (page: number) => void;
}

/** Предпросмотр до подтверждения, фактический итог — после. */
export function RunResult({ run, busy, onConfirm, onReload, editHref, onEdit, pageHref, onPage }: RunResultProps): JSX.Element {
    const [consent, setConsent] = useState(false);
    const confirmed = run.confirmed_at !== null;
    const replacing = run.filter.mode === 'replace_auto_assigned';
    const needsConsent = replacing && !confirmed;
    const blocked = busy || (needsConsent && !consent);

    return (
        <section className="card-body" data-rule-run-results>
            <div className="d-flex flex-wrap gap-2 align-items-start justify-content-between mb-3">
                <div>
                    <h2 className="h3 mb-1">{confirmed ? 'Результаты запуска' : 'Предпросмотр'}</h2>
                    <p className="text-secondary mb-0">{periodText(run.filter.from, run.filter.to)} · {replacing ? 'Замена автоматических назначений' : 'Безопасное заполнение'}</p>
                </div>
                <div className="btn-list">
                    {confirmed && run.pending > 0 && <button type="button" className="btn" onClick={onReload}>Обновить итог</button>}
                    <a className="btn" href={editHref} onClick={navClick(onEdit)}>Изменить выборку</a>
                </div>
            </div>

            {confirmed && (
                <>
                    <div className="vf-cx-h" role="status">
                        <h3 className="h4 mb-0">{run.pending > 0 ? 'Ожидают применения · ' + formatNumber(run.pending) : 'Применение завершено'}</h3>
                        {run.pending > 0 && <span className="vf-cx-s">Итог обновляется автоматически. Страницу можно закрыть.</span>}
                    </div>
                    <h3 className="h4">Фактические итоги</h3>
                    <dl className="vf-cx-kpi">
                        {run.counts.map(row => <div key={row.status}><dt>{resultLabel(row.status)}</dt><dd>{formatNumber(row.count)}</dd></div>)}
                    </dl>
                    {run.dispatch_failed && <p className="alert alert-warning">Часть операций ожидает отправки. Повторная отправка продолжит текущий запуск.</p>}
                </>
            )}

            {run.totals.length > 0 && (
                <>
                    <h3 className="h4">Изменения по валютам и направлениям</h3>
                    <TotalsTable rows={run.totals} />
                </>
            )}
            {run.totals.length === 0 && !confirmed && <p className="alert alert-info">В этой выборке нет изменений для применения.</p>}

            {run.reasons.length > 0 && (
                <>
                    <h3 className="h4">Почему изменятся или сохранятся значения</h3>
                    <ul className="list-inline mb-2">
                        {run.reasons.map((row) => <li key={row.reason} className="list-inline-item">{reasonLabel(row.reason)} — {formatNumber(row.count)}</li>)}
                    </ul>
                    <p className="text-secondary">У одной операции может быть несколько причин.</p>
                    <details className="mb-3">
                        <summary>Суммы по причинам</summary>
                        <div className="mt-2"><TotalsTable rows={run.totals_by_reason} /></div>
                    </details>
                </>
            )}

            {run.can_confirm && run.pending > 0 && (!confirmed || run.dispatch_failed) && (
                <form className="mb-3" data-rule-run-confirm onSubmit={(event) => { event.preventDefault(); if (!blocked) onConfirm(consent); }}>
                    {needsConsent && (
                        <label className="form-check mb-3">
                            <input type="checkbox" className="form-check-input" checked={consent} required onChange={(e) => setConsent(e.target.checked)} />
                            <span className="form-check-label">Подтверждаю замену назначений автоправил и ИИ в показанных операциях.</span>
                        </label>
                    )}
                    <button type="submit" className={confirmed ? 'btn' : 'btn btn-primary'} disabled={blocked}>
                        {busy ? 'Отправляю…' : confirmed ? 'Повторить отправку ожидающих' : 'Подтвердить запуск'}
                    </button>
                </form>
            )}

            {run.total > 0 && (
                <>
                    <h3 className="h4">Операции</h3>
                    <div className="table-responsive">
                        <table className="table vf-ops-table vf-cx-log">
                            <thead><tr><th>Дата операции</th><th className="text-end">Сумма</th><th>План и причины</th><th>Результат</th></tr></thead>
                            <tbody>{run.items.map((item) => <ItemRow key={item.transaction_id} item={item} />)}</tbody>
                        </table>
                    </div>
                    <Pagination page={run.page} perPage={run.limit} total={run.total} hrefFor={pageHref} onPage={onPage} />
                </>
            )}
        </section>
    );
}

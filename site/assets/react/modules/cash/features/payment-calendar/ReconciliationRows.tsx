import { money } from './calendar';
import { labels } from './reconciliation';
import type { Choice, Decisions, Row } from './reconciliation';

interface Props {
    rows: Row[];
    decisions: Decisions;
    disabled: boolean;
    choose: (row: Row, choice: Choice) => void;
}

export function ReconciliationRows({ rows, decisions, disabled, choose }: Props): JSX.Element {
    return (
        <div className="vf-cal-reconciliation-rows">
            {rows.map((r) => (
                <article key={r.key} className="vf-cal-reconciliation-row">
                    <div className="d-flex flex-wrap justify-content-between gap-2">
                        <strong>{r.direction === 'OUTFLOW' ? 'Расход' : 'Поступление'}</strong>
                        <span className={r.kind === 'exact' ? 'text-success' : 'text-muted'}>{labels[r.kind]}</span>
                    </div>
                    <div className="vf-cal-reconciliation-row__amounts">
                        <div>
                            <div className="text-muted">План · {r.date}</div>
                            <strong>{money(r.amount, r.currency)}</strong>
                            <div>{r.party ?? 'Без контрагента'}</div>
                            <small>{r.article} · {r.account ?? 'Без счёта'}</small>
                            {r.comment && <div>{r.comment}</div>}
                            {r.kind === 'ambiguous' && <div className="text-muted small">ID плана · {r.plan}</div>}
                        </div>
                        {r.transaction && r.actual && (
                            <div>
                                <a href={'/finance/cash-transactions/' + r.transaction} target="_blank" rel="noreferrer">
                                    Факт · {r.paid} ↗
                                </a>
                                <div><strong>{money(r.actual, r.currency)}</strong></div>
                                <div>{r.actualParty ?? 'Без контрагента'}</div>
                                <small>{r.actualArticle} · {r.actualAccount}</small>
                                {r.kind === 'ambiguous' && <div className="text-muted small">ID факта · {r.transaction}</div>}
                            </div>
                        )}
                    </div>
                    {r.transaction && (
                        <select
                            className="form-select"
                            aria-label={'Решение по плану ' + r.date + ' на ' + money(r.amount, r.currency) + ', факт ' + r.paid}
                            disabled={disabled}
                            value={decisions[r.key] ?? 'skip'}
                            onChange={(e) => choose(r, e.target.value as Choice)}
                        >
                            <option value="skip">Пропустить</option>
                            {r.kind === 'exact' ? (
                                <option value="auto">Связать и отметить оплаченным</option>
                            ) : (
                                <option value="confirm">Подтвердить оплату</option>
                            )}
                            <option value="reject">Отклонить и больше не предлагать</option>
                        </select>
                    )}
                </article>
            ))}
        </div>
    );
}

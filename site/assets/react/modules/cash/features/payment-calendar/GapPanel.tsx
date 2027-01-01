import { useState } from 'react';
import { gapCandidates, label, lowest, money, overdue, shift, status, title } from './calendar';
import type { Plan } from './calendar';
import { batch } from './changes';
import { Consequence } from './Consequence';
import type { Actions } from './Panels';
import { PlanList } from './PlanList';

export function GapPanel({ data, props, accounts, busy, save, open }: Actions): JSX.Element | null {
    const [chosen, pick] = useState<string[]>([]);
    const [date, set] = useState(data.gap?.end ?? shift(data.today, 14));
    const { gap, today } = data;
    if (!gap) return null;
    const plans = gapCandidates(data);
    const due = plans.filter(
        (p) => p.type === 'OUTFLOW' && p.status !== 'PAID' && p.date >= today && p.date <= gap.worst.date,
    );
    const movable = due.filter((p) => !p.frozen && !p.matched),
        fixed = due.filter((p) => p.frozen);
    const selected = movable.filter((p) => chosen.includes(p.id)),
        late = plans.filter((p) => p.type === 'INFLOW' && overdue(p, today));
    const source =
        data.currency !== 'ALL' &&
        Object.keys(data.accountSeries).find((id) => {
            const series = data.accountSeries[id];
            return Number(series[lowest(series, { from: today, to: gap.worst.date })]) > 0;
        });
    const command = selected.length && date > today ? batch('move', selected, date) : undefined;
    const select = (plan: Plan) => open({ kind: 'detail', plan, back: { kind: 'gap' } });
    return (
        <>
            <div className="offcanvas-body">
                <p className="vf-cal-lead">
                    Не хватит <strong className="is-neg">{money(gap.worst.amount.slice(1), data.currency)}</strong>{' '}
                    {label(gap.worst.date, true)}
                </p>
                {!!late.length && (
                    <>
                        <h3>Узнать, когда заплатят</h3>
                        <PlanList {...{ data, select }} items={late} />
                    </>
                )}
                {source && (
                    <p className="vf-cal-note">
                        На счёте «{data.accounts[source]}» есть свободные деньги. Перевод уменьшит нехватку на другом
                        счёте, но не общий разрыв.
                    </p>
                )}
                {!!movable.length && (
                    <>
                        <h3>
                            Перенести платежи{' '}
                            {props.canWrite && (
                                <button
                                    className="btn btn-link vf-cal-all"
                                    onClick={() =>
                                        pick(chosen.length === movable.length ? [] : movable.map((p) => p.id))
                                    }
                                >
                                    {chosen.length === movable.length ? 'Снять все' : 'Выбрать все'}
                                </button>
                            )}
                        </h3>
                        <ul className="vf-cal-list">
                            {movable.map((p) => (
                                <li key={p.id}>
                                    <label className="vf-cal-li">
                                        {props.canWrite && (
                                            <input
                                                type="checkbox"
                                                className="form-check-input"
                                                checked={chosen.includes(p.id)}
                                                onChange={(e) =>
                                                    pick(
                                                        e.target.checked
                                                            ? [...chosen, p.id]
                                                            : chosen.filter((id) => id !== p.id),
                                                    )
                                                }
                                            />
                                        )}
                                        <span className="vf-cal-li__main">
                                            <b>{title(p)}</b>
                                            <small>
                                                {label(p.date)} · {p.article}
                                            </small>
                                        </span>
                                        {money(p.amount, p.currency)}
                                    </label>
                                </li>
                            ))}
                        </ul>
                    </>
                )}
                {!!fixed.length && (
                    <>
                        <h3>Срок зафиксирован</h3>
                        <PlanList {...{ data, select }} items={fixed} />
                    </>
                )}
            </div>
            {props.canWrite && !!movable.length && (
                <div className="vf-cal-foot is-col">
                    <Consequence data={data} currency={data.currency} {...{ props, accounts, command }} />
                    <div className="vf-cal-foot__row">
                        <input
                            type="date"
                            aria-label="Новая дата"
                            className="form-control"
                            value={date}
                            min={shift(today, 1)}
                            onChange={(e) => set(e.target.value)}
                        />
                        <button
                            className="btn btn-primary"
                            disabled={busy || !command}
                            onClick={() => command && save(command)}
                        >
                            Перенести ({selected.length})
                        </button>
                    </div>
                </div>
            )}
        </>
    );
}

import type { DragBindings } from './usePlanDrag';
import { useState } from 'react';
import { createPortal } from 'react-dom';
import { useDialog } from '@/react/shared/ui/useDialog';
import { gapCandidates, label, lowest, money, overdue, shift, status, statusNames, sum, title } from './calendar';
import type { CalendarProps, Panel, Plan, Timeline } from './calendar';
import { batch } from './changes';
import type { Command } from './changes';
import { Consequence } from './Consequence';
import { PlanForm } from './PlanForm';

function OutsidePanel({ data, props, busy, save }: Actions): JSX.Element {
    return (
        <div className="offcanvas-body">
            <p>Отменённые операции и плановые переводы между счетами за период. Остаток они не меняют.</p>
            <ul className="vf-cal-list">
                {data.outside.map((p) => (
                    <li key={p.id} className="vf-cal-li">
                        <span className="vf-cal-li__main">
                            <b>{p.party || p.comment || p.article}</b>
                            <small>
                                {label(p.date)} · {p.article} · {data.accounts[p.account ?? ''] ?? 'Без счёта'}
                            </small>
                            <small>
                                {p.type === 'TRANSFER' && 'Перевод · '}
                                {p.status === 'CANCELED' ? 'Отменено' : statusNames[p.status]}
                            </small>
                        </span>
                        <span className="vf-cal-li__amt">
                            {p.type === 'INFLOW' ? '+' : p.type === 'OUTFLOW' ? '−' : ''}
                            {money(p.amount, p.currency)}
                        </span>
                        {props.canWrite && p.status !== 'CANCELED' && p.status !== 'PAID' && (
                            <button
                                className="btn btn-sm"
                                disabled={busy}
                                aria-label={'Отменить перевод ' + label(p.date) + ', ' + money(p.amount, p.currency)}
                                onClick={() => save(batch('cancel', [p]))}
                            >
                                Отменить
                            </button>
                        )}
                    </li>
                ))}
            </ul>
        </div>
    );
}
export interface Actions {
    data: Timeline;
    props: CalendarProps;
    accounts: string[];
    busy: boolean;
    save: (command: Command) => void;
    open: (panel?: Panel) => void;
}
interface PanelProps extends Actions {
    panel: Panel;
    error: string;
    refresh: () => void;
}
interface ListProps {
    bind?: DragBindings;
    items: Plan[];
    data: Timeline;
    select: (plan: Plan) => void;
}
export function PlanList({ items, data, select, bind }: ListProps): JSX.Element {
    return (
        <ul className="vf-cal-list">
            {items.map((p) => (
                <li key={p.id}>
                    <button {...bind?.(p)} className="vf-cal-li" onClick={() => select(p)}>
                        <span className="vf-cal-li__main">
                            <b>{title(p)}</b>
                            <small>
                                {label(p.day)} · {p.article} · {data.accounts[p.account ?? ''] ?? 'Без счёта'}
                            </small>
                            <small>
                                {overdue(p, data.today) ? 'Просрочено' : status(p)}
                                {p.moves?.length ? ' · Переносили' : ''}
                            </small>
                        </span>
                        <span className={'vf-cal-li__amt ' + (p.type === 'INFLOW' ? 'is-in' : '')}>
                            {p.type === 'INFLOW' ? '+' : '−'}
                            {money(p.amount, p.currency)}
                        </span>
                    </button>
                </li>
            ))}
        </ul>
    );
}
interface DetailProps extends Actions {
    panel: Extract<Panel, { kind: 'detail' }>;
}
function Detail({ panel, data, props, accounts, busy, save, open }: DetailProps): JSX.Element {
    const [date, set] = useState('');
    const p = panel.plan,
        paid = p.status === 'PAID',
        incoming = p.type === 'INFLOW',
        late = overdue(p, data.today);
    const can = props.canWrite && !paid && !p.matched;
    const move = batch('move', [p], date || p.date);
    const ready = date !== p.date && date >= data.today;
    return (
        <>
            <div className="offcanvas-body">
                {panel.back && (
                    <button className="btn btn-link" onClick={() => open(panel.back)}>
                        ← Назад
                    </button>
                )}
                <span className={'vf-cal-badge is-' + (late ? 'over' : paid ? 'paid' : 'plan')}>
                    {late ? 'Просрочено' : status(p)}
                </span>
                <h2 className="vf-cal-con">{title(p)}</h2>
                <div className={'vf-cal-sum ' + (incoming ? 'is-in' : '')}>
                    {incoming ? '+' : '−'}
                    {money(p.amount, p.currency)}
                </div>
                {late && (
                    <p className="vf-cal-note is-warn">
                        {incoming
                            ? 'Ждали ' +
                              label(p.date, true) +
                              ', деньги не пришли. В прогнозе остатка эта сумма не учтена.'
                            : 'Нужно было заплатить ' +
                              label(p.date, true) +
                              '. В прогнозе остатка эта сумма учтена сегодня.'}
                    </p>
                )}
                <dl className="vf-cal-dl">
                    <dt>Дата</dt>
                    <dd>
                        {label(p.date, true)} {p.date.slice(0, 4)}
                        {p.day !== p.date && ' · ' + status(p) + ' ' + label(p.day)}
                    </dd>
                    <dt>Статья</dt>
                    <dd>{p.article}</dd>
                    {p.source === 'AUTOFILL' && (
                        <>
                            <dt>Источник</dt>
                            <dd>Автозаполнение</dd>
                        </>
                    )}
                    <dt>Счёт</dt>
                    <dd>{data.accounts[p.account ?? ''] ?? 'Любой счёт'}</dd>
                    {p.comment && (
                        <>
                            <dt>Комментарий</dt>
                            <dd>{p.comment}</dd>
                        </>
                    )}
                    {p.moves?.length && (
                        <>
                            <dt>Переносы</dt>
                            <dd>{p.moves.map((m) => label(m.from) + ' → ' + label(m.to)).join(', ')}</dd>
                        </>
                    )}
                </dl>
                {p.deletedOperation ? (
                    <p>Связанная операция ДДС удалена. План остаётся оплаченным и не входит в прогноз.</p>
                ) : p.transactionId ? (
                    <p>
                        {p.confirmed ? 'Оплата подтверждена при сверке.' : 'Оплата найдена автоматически.'}{' '}
                        <a href={'/finance/cash-transactions/' + p.transactionId}>Открыть операцию ДДС</a>
                    </p>
                ) : paid && !p.matched ? (
                    <p>Оплата отмечена вручную без привязки к операции ДДС.</p>
                ) : null}
                {p.frozen && !paid && <p className="vf-cal-note">Срок зафиксирован</p>}
                {can && !p.frozen && (
                    <div className="vf-cal-move">
                        <label htmlFor="move-date" className="form-label">
                            {late && incoming ? 'Новая ожидаемая дата' : 'Перенести на дату'}
                        </label>
                        <div className="vf-cal-quick">
                            {[1, 3, 7].map((n) => (
                                <button
                                    key={n}
                                    className="btn btn-sm"
                                    onClick={() => set(shift(late ? data.today : p.date, late && n === 1 ? 0 : n))}
                                >
                                    {late && n === 1 ? 'Сегодня' : n === 1 ? '+1 день' : n === 3 ? '+3 дня' : '+7 дней'}
                                </button>
                            ))}
                        </div>
                        <input
                            id="move-date"
                            type="date"
                            className="form-control"
                            value={date}
                            min={data.today}
                            onChange={(e) => set(e.target.value)}
                        />
                        {date && date < data.today && (
                            <p className="vf-cal-err">Выберите сегодня или более позднюю дату.</p>
                        )}
                        <Consequence
                            data={data}
                            currency={
                                data.currency === 'ALL' && data.excluded?.includes(p.currency)
                                    ? p.currency
                                    : data.currency
                            }
                            {...{ props, accounts }}
                            command={ready || (!incoming && !late && !date) ? move : undefined}
                            offer={!incoming && !late ? set : undefined}
                        />
                    </div>
                )}
            </div>
            {props.canWrite && !p.matched && (
                <div className="vf-cal-foot">
                    {paid ? (
                        <button disabled={busy} className="btn" onClick={() => save(batch('return', [p]))}>
                            Вернуть в план
                        </button>
                    ) : (
                        <>
                            {ready && (
                                <button disabled={busy} className="btn btn-primary" onClick={() => save(move)}>
                                    Перенести на {label(date)}
                                </button>
                            )}
                            <button
                                disabled={busy}
                                className={'btn ' + (ready ? '' : 'btn-primary')}
                                onClick={() => save(batch('pay', [p]))}
                            >
                                {incoming ? 'Отметить полученным' : 'Отметить оплаченным'}
                            </button>
                            {p.status !== 'APPROVED' && (
                                <button disabled={busy} className="btn" onClick={() => save(batch('approve', [p]))}>
                                    Согласовать
                                </button>
                            )}
                            <button
                                disabled={busy}
                                className="btn"
                                onClick={() => open({ kind: 'form', plan: p, preset: p })}
                            >
                                Изменить
                            </button>
                            <button
                                disabled={busy}
                                className="btn btn-link vf-cal-del"
                                onClick={() => save(batch('cancel', [p]))}
                            >
                                Удалить
                            </button>
                        </>
                    )}
                </div>
            )}
        </>
    );
}
function GapPanel({ data, props, accounts, busy, save, open }: Actions): JSX.Element | null {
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
export function Panels({ panel, error, refresh, ...a }: PanelProps): JSX.Element {
    const { open, data, props, busy, save } = a;
    const close = () => {
        if (!busy) open();
    };
    const ref = useDialog(close);
    const items = 'items' in panel ? panel.items : [];
    const pending = items.filter((p) => p.status !== 'PAID' && !p.matched);
    const heading =
        panel.kind === 'form'
            ? panel.plan
                ? 'Изменить операцию'
                : 'Новая операция'
            : panel.kind === 'gap'
              ? 'Как закрыть разрыв'
              : panel.kind === 'outside'
                ? 'Вне прогноза'
                : panel.kind === 'late'
                  ? 'Просроченные операции'
                  : (panel.kind === 'detail' ? panel.plan : items[0]).type === 'INFLOW'
                    ? panel.kind === 'detail'
                        ? 'Поступление'
                        : 'Поступления за день'
                    : panel.kind === 'detail'
                      ? 'Платёж'
                      : 'Платежи за день';
    return createPortal(
        <div className="vf-cal">
            <div className="offcanvas-backdrop fade show" onClick={close} />
            <div
                className="offcanvas offcanvas-end show vf-cal-panel"
                tabIndex={-1}
                role="dialog"
                aria-modal="true"
                aria-label={heading}
                ref={ref}
            >
                <div className="offcanvas-header">
                    <h2 className="offcanvas-title">{heading}</h2>
                    <button className="btn-close" aria-label="Закрыть" data-autofocus disabled={busy} onClick={close} />
                </div>
                {error && (
                    <div role="alert" className="alert alert-danger">
                        {error}
                        <button className="btn btn-sm" onClick={refresh}>
                            Обновить
                        </button>
                    </div>
                )}
                {panel.kind === 'form' ? (
                    <PlanForm {...a} panel={panel} />
                ) : panel.kind === 'detail' ? (
                    <Detail {...a} panel={panel} />
                ) : panel.kind === 'gap' ? (
                    <GapPanel {...a} />
                ) : panel.kind === 'outside' ? (
                    <OutsidePanel {...a} />
                ) : (
                    <>
                        <div className="offcanvas-body">
                            <p>
                                {panel.kind === 'late'
                                    ? 'Отметьте, что прошло, или укажите новую дату.'
                                    : label(items[0].day, true) +
                                      ' · ' +
                                      money(sum(items.map((p) => p.amount)), items[0].currency)}
                            </p>
                            <PlanList
                                data={data}
                                items={items}
                                select={(plan) => open({ kind: 'detail', plan, back: panel })}
                            />
                        </div>
                        {props.canWrite && !!pending.length && (
                            <div className="vf-cal-foot">
                                <button
                                    className="btn btn-primary"
                                    disabled={busy}
                                    onClick={() => save(batch('pay', pending))}
                                >
                                    Отметить все
                                </button>
                            </div>
                        )}
                    </>
                )}
            </div>
        </div>,
        document.body,
    );
}

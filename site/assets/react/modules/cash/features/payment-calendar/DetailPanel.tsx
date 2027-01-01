import { useState } from 'react';
import { label, money, overdue, shift, state, status, sum, title } from './calendar';
import type { Panel } from './calendar';
import { batch } from './changes';
import { Consequence } from './Consequence';
import type { Actions } from './Panels';


interface DetailProps extends Actions {
    panel: Extract<Panel, { kind: 'detail' }>;
}
export function DetailPanel({ panel, data, props, accounts, busy, save, open }: DetailProps): JSX.Element {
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
                    {state(p, data.today)}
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

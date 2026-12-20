import { label, money, shift } from './calendar';
import { monthEnd, moveWeekend } from './monthFill';
import type { Suggestion, Suggestions } from './monthFill';
interface Props {
    item: Suggestion;
    accounts: Suggestions['accounts'];
    from: string;
    weekend: boolean;
    edit: (patch: Partial<Suggestion>) => void;
}
const frequencies = { monthly: 'Ежемесячно', weekly: 'Еженедельно', once: 'Разовый платёж' };
const levels = { high: 'Высокая', medium: 'Средняя', low: 'Низкая' };
export function FillRow({ item, accounts, from, weekend, edit }: Props): JSX.Element {
    const {
        blocked,
        amount,
        article,
        currency,
        party,
        purpose,
        history,
        months,
        confidence,
        frequency,
        selected,
        until,
    } = item;
    const date = weekend && item.date.length === 10 ? moveWeekend(item.date) : item.date;
    const end = monthEnd(from.slice(0, 7));
    const income = item.type === 'INFLOW';
    const name = party || purpose;
    return (
        <article className={'vf-cal-option' + (selected && !blocked ? ' is-selected' : '')}>
            <label className="d-flex align-items-start gap-2">
                <input
                    className="form-check-input flex-shrink-0"
                    type="checkbox"
                    checked={!blocked && selected}
                    disabled={!!blocked}
                    onChange={(e) => edit({ selected: e.target.checked })}
                />
                <span className="flex-fill">
                    <strong>{article}</strong>
                    {name && <> · {name}</>}
                    <small className="d-block text-secondary">
                        {date ? label(date) : 'Выберите дату'} · {frequencies[frequency]} ·{' '}
                        {income ? 'Поступление' : 'Расход'}
                    </small>
                </span>
                <strong className={income ? 'text-success' : ''}>
                    {income ? '+' : '−'}
                    {/^[0-9]{1,12}([.,][0-9]{1,2})?$/.test(amount) ? money(amount.replace(',', '.'), currency) : '…'}
                </strong>
            </label>
            {blocked && (
                <div className="mt-2 text-secondary">
                    {blocked.reason} · {label(blocked.date)}
                </div>
            )}
            {item.stale && <div className="mt-2 text-warning">За последние два месяца платежей нет</div>}
            {item.outlier && <div className="mt-2 text-warning">Последняя сумма отличается более чем на 10%</div>}
            <details className="mt-2">
                <summary>
                    {levels[confidence]} уверенность · {months} из 6 мес. · История
                </summary>
                <p className="my-2">
                    {frequency === 'once'
                        ? 'Операция прошлого месяца.'
                        : 'Предложена медиана или сумма трёх последних одинаковых платежей.'}{' '}
                    Высокая уверенность требует минимум пяти месяцев, стабильных дат и отклонения суммы в пределах 10%.
                </p>
                {history.map((h, i) => (
                    <div className="d-flex justify-content-between" key={i}>
                        <span>{label(h.date, true)}</span>
                        {money(h.amount, currency)}
                    </div>
                ))}
            </details>
            {selected && !blocked && (
                <>
                    <div className="vf-cal-fields">
                        <label>
                            Дата
                            <input
                                className="form-control"
                                type="date"
                                min={from}
                                max={end}
                                value={item.date}
                                onChange={(e) => edit({ date: e.target.value })}
                            />
                        </label>
                        <label>
                            Сумма, {currency}
                            <input
                                aria-label="Сумма"
                                inputMode="decimal"
                                className="form-control"
                                value={amount}
                                onChange={(e) => edit({ amount: e.target.value })}
                            />
                        </label>
                        <label>
                            Счёт
                            <select
                                className="form-select"
                                value={item.account ?? ''}
                                onChange={(e) => edit({ account: e.target.value || null })}
                            >
                                <option value="">Без счёта</option>
                                {accounts
                                    .filter((a) => a.currency === currency)
                                    .map((a) => (
                                        <option key={a.id} value={a.id}>
                                            {a.name}
                                        </option>
                                    ))}
                            </select>
                        </label>
                    </div>
                    {weekend && date !== item.date && <small>Перенос на {label(date, true)}</small>}
                    {frequency === 'monthly' && (
                        <div className="mt-2">
                            <label>
                                <input
                                    type="checkbox"
                                    className="form-check-input me-2"
                                    checked={until !== undefined}
                                    onChange={(e) =>
                                        edit({
                                            until: e.target.checked ? monthEnd(shift(end, 1).slice(0, 7)) : undefined,
                                        })
                                    }
                                />
                                Повторять ежемесячно
                            </label>
                            {until !== undefined && (
                                <label className="d-block mt-2">
                                    До даты включительно
                                    <input
                                        type="date"
                                        className="form-control"
                                        min={shift(end, 1)}
                                        value={until}
                                        onChange={(e) => edit({ until: e.target.value })}
                                    />
                                </label>
                            )}
                        </div>
                    )}
                </>
            )}
        </article>
    );
}

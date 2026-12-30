import type { GridActions } from './drag.types';
import { useState } from 'react';
import { DropdownMenu } from '@/react/shared/ui/DropdownMenu';
import { columns, contains, label, lowest, money, noRowFilters, overdue, shift, statusNames } from './calendar';
import type { Plan, Timeline, View, Panel } from './calendar';
import { TimelineGrid } from './TimelineGrid';

interface Props extends GridActions {
    data: Timeline;
    view: View;
    write: boolean;
    open: (panel: Panel) => void;
    update: (v: Partial<View>) => void;
}
function Filters({
    data,
    view,
    update,
    close,
}: Pick<Props, 'view' | 'data' | 'update'> & { close: () => void }): JSX.Element {
    const [draft, set] = useState(view);
    const ids = Object.keys(data.accounts).filter(
            (id) => view.currency === 'ALL' || data.accountCurrencies[id] === view.currency,
        ),
        selected = draft.accounts.length ? draft.accounts : ids;
    const apply = () => {
        update({ ...draft, text: draft.text.trim() });
        close();
    };
    return (
        <>
            <div className="vf-cal-pop">
                <fieldset>
                    <legend>Счета</legend>
                    {ids.map((id) => (
                        <label key={id} className="form-check">
                            <input
                                className="form-check-input"
                                type="checkbox"
                                checked={selected.includes(id)}
                                disabled={selected.length === 1 && selected[0] === id}
                                onChange={() => {
                                    const accounts = selected.includes(id)
                                        ? selected.filter((x) => x !== id)
                                        : [...selected, id];
                                    set({ ...draft, accounts: accounts.length === ids.length ? [] : accounts });
                                }}
                            />
                            {data.accounts[id]} · {data.accountCurrencies[id]}
                        </label>
                    ))}
                    <p>Меняют остаток, карточки и строки.</p>
                </fieldset>
                <fieldset>
                    <legend>Операции</legend>
                    <input
                        type="search"
                        className="form-control mb-3"
                        aria-label="Поиск операций"
                        placeholder="Контрагент, статья, комментарий"
                        value={draft.text}
                        onChange={(e) => set({ ...draft, text: e.target.value })}
                        onKeyDown={(e) => {
                            if (e.key === 'Enter') apply();
                        }}
                    />
                    <select
                        className="form-select mb-3"
                        aria-label="Статус"
                        value={draft.status}
                        onChange={(e) => {
                            const status = e.target.value as View['status'];
                            set({
                                ...draft,
                                status,
                                hidePaid: draft.hidePaid && status !== 'PAID',
                            });
                        }}
                    >
                        <option value="all">Любой статус</option>
                        {(Object.keys(statusNames) as Plan['status'][]).map((code) => (
                            <option key={code} value={code}>
                                {statusNames[code]}
                            </option>
                        ))}
                    </select>
                    <div className="btn-group mb-3">
                        {(['all', 'INFLOW', 'OUTFLOW'] as const).map((type) => (
                            <button
                                key={type}
                                className={'btn btn-sm ' + (draft.type === type ? 'btn-primary' : '')}
                                onClick={() => set({ ...draft, type })}
                            >
                                {type === 'all' ? 'Все' : type === 'INFLOW' ? 'Поступления' : 'Платежи'}
                            </button>
                        ))}
                    </div>
                    {(['hidePaid', 'onlyMoved'] as const).map((k) => (
                        <label className="form-check" key={k}>
                            <input
                                type="checkbox"
                                className="form-check-input"
                                checked={draft[k]}
                                disabled={k === 'hidePaid' && draft.status === 'PAID'}
                                onChange={() => set({ ...draft, [k]: !draft[k] })}
                            />
                            {k === 'hidePaid' ? 'Скрыть оплаченные' : 'Только перенесённые'}
                        </label>
                    ))}
                    <p>Меняют только строки. Остатки и карточки остаются прежними.</p>
                </fieldset>
            </div>
            <div className="vf-cal-pop__foot">
                <button className="btn" onClick={() => set({ ...view, accounts: [], ...noRowFilters })}>
                    Сбросить
                </button>
                <button className="btn btn-primary" onClick={apply}>
                    Готово
                </button>
            </div>
        </>
    );
}
export function CalendarView({
    view,
    update,
    open,
    write,
    data,
    save,
    csrfToken,
    canMove,
    separate,
    setSeparate,
}: Props): JSX.Element {
    const [highlight, setHighlight] = useState('');
    const { today, gap, unavailableReason, plans } = data;
    const cols = columns(view),
        period = { from: cols[0].from, to: cols[cols.length - 1].to },
        week = view.scale === 'week',
        past = period.to < today,
        now = contains(period, today);
    const late = plans.filter((p) => overdue(p, today));
    const negativeAccounts = Object.entries(data.accountGaps ?? {}).filter(([, g]) => g);
    const negativeCurrencies = Object.entries(data.currencyGaps ?? {}).filter(([, g]) => g);
    const excluded = data.excluded ?? [];
    const low = unavailableReason ? '' : lowest(data.series, { ...period, from: now ? today : period.from });
    const filters =
        Number(view.type !== 'all') +
        Number(view.hidePaid) +
        Number(view.onlyMoved) +
        Number(!!view.accounts.length) +
        Number(view.status !== 'all') +
        Number(!!view.text);
    function show(d: string) {
        setHighlight(d);
        if (!contains(period, d)) update({ start: shift(d, week ? -7 : -5) });
    }
    const n = week ? 56 : 14;
    return (
        <>
            <div className="vf-cal-alerts">
                {unavailableReason ? (
                    <div className="vf-cal-alert is-warn" role="alert">
                        {unavailableReason}
                    </div>
                ) : gap ? (
                    <div className="vf-cal-alert is-danger">
                        <i className="ti ti-alert-triangle" />
                        <div>
                            <strong>Не хватит {money(gap.worst.amount.slice(1), view.currency)}.</strong> Минус с{' '}
                            {label(gap.start, true)}
                            {gap.end ? ' по ' + label(shift(gap.end, -1), true) : ''}, хуже всего{' '}
                            {label(gap.worst.date, true)}.
                        </div>
                        <div className="btn-list">
                            <button className="btn btn-sm" onClick={() => show(gap.worst.date)}>
                                Показать
                            </button>
                            <button className="btn btn-sm btn-primary" onClick={() => open({ kind: 'gap' })}>
                                Как закрыть
                            </button>
                        </div>
                    </div>
                ) : !negativeAccounts.length && !negativeCurrencies.length && !excluded.length ? (
                    <div className="vf-cal-alert is-ok">
                        <i className="ti ti-check" />
                        Разрывов в ближайшие 60 дней нет
                    </div>
                ) : null}
                {!!excluded.length && (
                    <div className="vf-cal-alert is-warn" role="alert">
                        В итоге нет {excluded.join(', ')} — отсутствует курс ЦБ за период.
                    </div>
                )}
                {view.currency === 'ALL' &&
                    Object.keys(data.currencyGaps ?? {}).length > 1 &&
                    negativeCurrencies.map(
                        ([code, g]) =>
                            g && (
                                <button
                                    key={code}
                                    className="vf-cal-alert is-warn is-btn"
                                    onClick={() =>
                                        update({
                                            currency: code,
                                            accounts: view.accounts.filter((id) => data.accountCurrencies[id] === code),
                                        })
                                    }
                                >
                                    {label(g.worst.date)} не хватит {money(g.worst.amount.slice(1), code)}
                                </button>
                            ),
                    )}
                {negativeAccounts.map(
                    ([id, g]) =>
                        g && (
                            <button key={id} className="vf-cal-alert is-warn is-btn" onClick={() => show(g.worst.date)}>
                                На счёте «{data.accounts[id]}» не хватит{' '}
                                {money(g.worst.amount.slice(1), data.accountCurrencies[id])} {label(g.worst.date)}
                            </button>
                        ),
                )}
                {plans.some((p) => p.deletedOperation) && (
                    <div className="vf-cal-alert is-warn" role="alert">
                        Есть оплаченные планы с удалёнными операциями ДДС. Эти планы не входят в прогноз.
                    </div>
                )}
                {!!late.length && (
                    <button
                        className="vf-cal-alert is-warn is-btn vf-cal-overdue"
                        onClick={() => open({ kind: 'late', items: late })}
                    >
                        <i className="ti ti-alert-circle" />
                        <span>{late.length} просрочено</span>
                        <u>Разобрать</u>
                    </button>
                )}
            </div>
            {!unavailableReason && (
                <>
                    <dl className="card vf-cal-kpi">
                        {[
                            [
                                now ? 'Сейчас на счетах' : 'Остаток на начало',
                                data.opening,
                                now ? 'факт, ' + label(today) : label(period.from),
                            ],
                            [past ? 'Поступило' : 'Поступит', data.inflow, 'до ' + label(period.to)],
                            [past ? 'Списано' : 'Спишется', data.outflow, 'до ' + label(period.to)],
                            ['Остаток на конец', data.closing, label(period.to)],
                            ['Минимальный остаток', data.series[low], label(low)],
                        ].map(([name, value, sub], i) => (
                            <div key={name}>
                                <dt>{name}</dt>
                                <dd className={value.startsWith('-') ? 'is-neg' : i === 1 ? 'is-in' : ''}>
                                    {Number(value) ? (i === 1 ? '+' : i === 2 ? '−' : '') : ''}
                                    {money(value, view.currency)}
                                </dd>
                                <dd className="vf-cal-kpi__sub">{sub}</dd>
                            </div>
                        ))}
                    </dl>
                    {data.fxDifference !== '0.00' && <p>Курсовая разница с округлением: {money(data.fxDifference)}</p>}
                    {data.adjustment !== '0.00' && (
                        <p>Поправка на ввод остатков: {money(data.adjustment, view.currency)}</p>
                    )}
                </>
            )}
            <div className="card">
                <div className="vf-cal-bar0">
                    <div className="vf-cal-nav">
                        <button
                            aria-label="Назад"
                            className="btn vf-ops-icon"
                            onClick={() => update({ start: shift(period.from, -n) })}
                        >
                            ‹
                        </button>
                        <strong>
                            {label(period.from)} — {label(period.to)} {period.to.slice(0, 4)}
                        </strong>
                        <button
                            className="btn vf-ops-icon"
                            aria-label="Вперёд"
                            onClick={() => update({ start: shift(period.from, n) })}
                        >
                            ›
                        </button>
                        <button className="btn btn-sm" onClick={() => update({ start: shift(today, week ? -7 : -2) })}>
                            Сегодня
                        </button>
                    </div>
                    <div className="btn-group vf-cal-seg">
                        {(['day', 'week'] as const).map((scale) => (
                            <button
                                key={scale}
                                aria-pressed={scale === view.scale}
                                className={'btn btn-sm ' + (scale === view.scale ? 'active' : '')}
                                onClick={() => update({ scale })}
                            >
                                {scale === 'day' ? 'Дни' : 'Недели'}
                            </button>
                        ))}
                    </div>
                    <div className="vf-cal-by">
                        <span>Строки</span>
                        <div className="btn-group vf-cal-seg">
                            {(['articles', 'accounts'] as const).map((rows) => (
                                <button
                                    key={rows}
                                    className={'btn btn-sm ' + (rows === view.rows ? 'active' : '')}
                                    aria-pressed={rows === view.rows}
                                    onClick={() => update({ rows })}
                                >
                                    {rows === 'articles' ? 'Статьи' : 'Счета'}
                                </button>
                            ))}
                        </div>
                    </div>
                    <div className="vf-cal-filt">
                        <DropdownMenu
                            label={<>Фильтры {filters > 0 && <span className="vf-cal-count">{filters}</span>}</>}
                            buttonClassName="btn btn-sm dropdown-toggle"
                            panelClassName="vf-cal-filters"
                        >
                            {(close) => <Filters data={data} view={view} update={update} close={close} />}
                        </DropdownMenu>
                    </div>
                </div>
                <TimelineGrid
                    {...{ view, data, open, write, highlight, save, csrfToken, canMove, separate, setSeparate }}
                />
                {!!data.outside.length && (
                    <button className="btn btn-link vf-cal-outside" onClick={() => open({ kind: 'outside' })}>
                        Вне прогноза: {data.outside.length} — отменённые и переводы
                    </button>
                )}
            </div>
        </>
    );
}

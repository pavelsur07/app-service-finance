import type { GridActions } from './drag.types';
import { usePlanDrag } from './usePlanDrag';
import { MoveOverlay } from './MoveOverlay';
import { groups, unit } from './calendar';
import { Fragment } from 'react';
import type { ReactNode } from 'react';
import { columns, compact, contains, dateOf, label, mark, money, overdue, state, sum, title, visible } from './calendar';
import type { Direction, Panel, Period, Plan, Preset, Timeline, View } from './calendar';
import { BalanceRows } from './BalanceRows';
import { TimelineDays } from './TimelineDays';

export interface GridProps extends GridActions {
    data: Timeline;
    view: View;
    write: boolean;
    open: (panel: Panel) => void;
    highlight: string;
}
interface Lane {
    name: string;
    items: Plan[];
    preset: Preset;
}
export function TimelineGrid({
    data,
    view,
    write,
    open,
    highlight,
    save,
    csrfToken,
    canMove,
    separate,
    setSeparate,
}: GridProps): JSX.Element {
    const cols = columns(view),
        week = view.scale === 'week',
        period = { from: cols[0].from, to: cols[cols.length - 1].to };
    const { today, plans, accounts, unavailableReason } = data;
    const { drag, bind, cancel } = usePlanDrag(today, week, write && canMove);

    const shown = visible(plans, view, period);
    const accountIds = (view.accounts.length ? view.accounts : Object.keys(accounts)).filter(
        (id) => view.currency === 'ALL' || data.accountCurrencies[id] === view.currency,
    );
    const unassigned = [...new Set(plans.filter((p) => !p.account).map((p) => p.currency))];
    const past = cols.filter((c) => c.to < today).length;
    const style = { gridTemplateColumns: '220px repeat(' + cols.length + ',minmax(' + (week ? 112 : 64) + 'px,1fr))' };
    const cell = (c: Period) =>
        'vf-cal-cell ' +
        (contains(c, today)
            ? 'is-today'
            : c.to < today
              ? 'is-past'
              : !week && [0, 6].includes(dateOf(c.from).getUTCDay())
                ? 'is-off'
                : '') +
        (contains(c, highlight) ? ' is-hl' : '') +
        (drag?.date && contains(c, drag.date) ? ' is-drop' : '');
    function row(key: string, name: ReactNode, kind: string, render: (c: Period, i: number) => ReactNode) {
        return (
            <div key={key} className={'vf-cal-row vf-cal-row--' + kind} style={style}>
                <div className="vf-cal-lab">{name}</div>
                {cols.map(render)}
            </div>
        );
    }
    function chip(items: Plan[]) {
        const p = items[0],
            paid = items.every((x) => x.status === 'PAID'),
            incoming = p.type === 'INFLOW';
        const flag = mark(
            items.some((x) => overdue(x, today)),
            paid,
            items.some((x) => !!x.moves?.length),
        );
        const info = items
            .map((x) =>
                [
                    title(x),
                    money(x.amount, x.currency),
                    x.article,
                    accounts[x.account ?? ''] ?? 'Без счёта',
                    state(x, today),
                    label(x.day, true),
                ].join(' · '),
            )
            .join('\n');
        return (
            <button
                {...(items.length === 1 ? bind(p) : {})}
                key={p.id}
                type="button"
                className={
                    'vf-cal-chip is-' + flag + (incoming ? ' is-in' : '') + (items.length > 1 ? ' is-stack' : '')
                }
                title={info}
                aria-label={info}
                onClick={() => open(items.length > 1 ? { kind: 'group', items } : { kind: 'detail', plan: p })}
            >
                {flag && (
                    <i
                        aria-hidden
                        className={
                            'ti ti-' +
                            (flag === 'paid' ? 'check' : flag === 'over' ? 'exclamation-mark' : 'arrow-forward-up')
                        }
                    />
                )}
                {week && dateOf(p.day).getUTCDate() + ' · '}
                {incoming ? '+' : '−'}
                {compact(sum(items.map((x) => x.amount)))}
                {items.length > 1 && <small>×{items.length}</small>}
            </button>
        );
    }
    function lane({ name, items, preset }: Lane) {
        const total = sum(items.filter((p) => p.type !== 'INFLOW' || !overdue(p, today)).map((p) => p.amount));
        return row(
            (preset.account ?? preset.category ?? 'none') + preset.currency,
            <>
                <span title={name}>{name}</span>
                {preset.category && (
                    <small>
                        {preset.type === 'INFLOW' ? '+' : '−'}
                        {money(total, preset.currency)}
                    </small>
                )}
            </>,
            'lane',
            (c) => {
                const chips = groups(items.filter((x) => contains(c, x.day)));
                const date = c.from < today ? today : c.from;
                return (
                    <div key={c.from} className={cell(c) + ' vf-cal-slot'}>
                        {separate ? chips.flat().map((p) => chip([p])) : chips.map(chip)}
                        {write && !chips.length && c.to >= today && (
                            <button
                                type="button"
                                className="vf-cal-add"
                                aria-label={'Добавить: ' + name + ', ' + label(date)}
                                onClick={() => open({ kind: 'form', preset: { ...preset, date } })}
                            >
                                +
                            </button>
                        )}
                    </div>
                );
            },
        );
    }
    const byAccount = [
        ...accountIds.map((id) => ({ id, currency: data.accountCurrencies[id] })),
        ...unassigned.map((currency) => ({ id: '', currency })),
    ].map(({ id, currency }) => ({
        name: (accounts[id] ?? 'Без счёта') + ' · ' + unit(currency),
        items: shown.filter((p) => (p.account ?? '') === id && p.currency === currency),
        preset: { account: id || null, currency },
    }));
    const directions: Direction[] = ['INFLOW', 'OUTFLOW'];
    return (
        <>
            {drag && <MoveOverlay key={drag.plan.id + drag.date} {...{ drag, cancel, save, csrfToken }} />}
            {write && (
                <div className="vf-cal-hint">
                    <span className="d-none d-md-inline">Перетащите платёж по горизонтали для смены даты.</span>
                    <span className="d-md-none">Удерживайте платёж и сдвиньте вбок для смены даты.</span>
                    <label className="d-none d-md-inline">
                        <input
                            type="checkbox"
                            className="form-check-input me-2"
                            checked={separate}
                            onChange={(e) => setSeparate(e.target.checked)}
                        />
                        Показывать платежи по отдельности
                    </label>
                </div>
            )}
            <div className="vf-cal-scroll" tabIndex={0} role="region" aria-label="Платёжный календарь">
                <div style={{ minWidth: 220 + cols.length * (week ? 112 : 64) }}>
                    <div className="vf-cal-row vf-cal-band" style={style}>
                        <div className="vf-cal-lab" />
                        {past > 0 && <div style={{ gridColumn: 'span ' + past }}>Факт</div>}
                        {past < cols.length && (
                            <div className="is-plan" style={{ gridColumn: 'span ' + (cols.length - past) }}>
                                Прогноз
                            </div>
                        )}
                    </div>
                    {row('head', 'Итого · ' + unit(view.currency), 'head', (c) => (
                        <div
                            key={c.from}
                            data-from={c.from}
                            className={
                                cell(c) +
                                ' vf-cal-head' +
                                (!week && [0, 6].includes(dateOf(c.from).getUTCDay()) ? ' is-weekend' : '')
                            }
                        >
                            <span>
                                {contains(c, today)
                                    ? week
                                        ? 'эта неделя'
                                        : 'сегодня'
                                    : week
                                      ? 'неделя'
                                      : dateOf(c.from).toLocaleDateString('ru-RU', {
                                            weekday: 'short',
                                            timeZone: 'UTC',
                                        })}
                            </span>
                            <b>{week ? label(c.from) + ' – ' + label(c.to) : dateOf(c.from).getUTCDate()}</b>
                        </div>
                    ))}
                    <BalanceRows {...{ data, view, cols, accountIds, unassigned, cell, row }} />
                    {view.rows === 'accounts'
                        ? byAccount.map(lane)
                        : directions.map((type) => {
                              const items = shown.filter((p) => p.type === type);
                              return items.length ? (
                                  <Fragment key={type}>
                                      <div className="vf-cal-group">
                                          {type === 'INFLOW' ? 'Поступления' : 'Платежи'}
                                      </div>
                                      {[...new Set(items.map((p) => p.category + p.currency))].map((key) => {
                                          const list = items.filter((p) => p.category + p.currency === key);
                                          const { category, currency } = list[0];
                                          return lane({
                                              name: list[0].article + ' · ' + unit(currency),
                                              items: list,
                                              preset: { category, type, currency },
                                          });
                                      })}
                                  </Fragment>
                              ) : null;
                          })}
                    {!shown.length && <div className="vf-cal-none">В этом периоде нет платежей с такими фильтрами</div>}
                    {!unavailableReason &&
                        directions.map((type) =>
                            row(
                                type,
                                (type === 'INFLOW' ? 'Поступит' : 'Спишется') + ' за ' + (week ? 'неделю' : 'день'),
                                'sum',
                                (c) => {
                                    const value = sum(
                                        Object.entries(data.flows)
                                            .filter(([date]) => contains(c, date))
                                            .map(([, row]) => row[type] ?? '0.00'),
                                    );
                                    return (
                                        <div
                                            key={c.from}
                                            className={
                                                cell(c) +
                                                ' vf-cal-num ' +
                                                (Number(value) ? (type === 'INFLOW' ? 'is-in' : '') : 'is-zero')
                                            }
                                        >
                                            {Number(value) ? (type === 'INFLOW' ? '+' : '−') + compact(value) : '—'}
                                        </div>
                                    );
                                },
                            ),
                        )}
                </div>
            </div>
            <div className="vf-cal-legend">
                к — тысячи, точные суммы при наведении <span>! Просрочено</span>
                <span>✓ Оплачено</span>
                <span>↪ Переносили</span>
            </div>
            <TimelineDays from={period.from} {...{ data, view, shown, write, bind, open }} />
        </>
    );
}

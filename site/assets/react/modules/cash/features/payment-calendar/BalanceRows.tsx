import { unit } from './calendar';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { compact, contains, lowest, money, overdue, sum, title } from './calendar';
import type { Direction, Period, Plan, Series, Timeline, View } from './calendar';

interface Props {
    data: Timeline;
    view: View;
    cols: Period[];
    accountIds: string[];
    unassigned: string[];
    cell: (c: Period) => string;
    row: (key: string, name: ReactNode, kind: string, render: (c: Period, i: number) => ReactNode) => JSX.Element;
}

export function BalanceRows({ data, view, cols, accountIds, unassigned, cell, row }: Props): JSX.Element | null {
    const { today, accounts, plans } = data;
    const week = view.scale === 'week';
    const [expanded, setExpanded] = useState(true);
    if (data.unavailableReason) return null;

    function number(c: Period, value: string, small = false, min?: string, currency = view.currency) {
        return (
            <div
                key={c.from}
                title={money(value, currency)}
                className={
                    cell(c) + ' vf-cal-num' + (small ? ' is-small' : '') + (Number(min ?? value) < 0 ? ' is-neg' : '')
                }
            >
                {compact(value)}
                {week && min && Number(min) < 0 && min !== value && <small>мин {compact(min)}</small>}
            </div>
        );
    }
    function balances(series: Series, small = false, currency = view.currency) {
        return (c: Period) => number(c, series[c.to], small, series[lowest(series, c)], currency);
    }
    const bars = cols.map((c) => {
        const low = Number(data.series[lowest(data.series, c)]);
        return low < 0 ? low : Number(data.series[c.to]);
    });
    const hi = Math.max(0, ...bars),
        k = 52 / (hi - Math.min(0, ...bars) || 1),
        zero = 8 + hi * k;
    function unassignedFlow(c: Period, type: Direction, items: Plan[]) {
        return sum(
            items
                .filter(
                    (p) =>
                        p.status !== 'PAID' &&
                        p.type === type &&
                        (!overdue(p, today) || type === 'OUTFLOW') &&
                        contains(c, overdue(p, today) ? today : p.day),
                )
                .map((p) => p.amount),
        );
    }
    return (
        <>
            {row('chart', <span className="vf-cal-cap">График остатка</span>, 'plain', (c, i) => (
                <div key={c.from} className={cell(c) + ' vf-cal-bars'}>
                    <i className="vf-cal-zero" style={{ top: zero }} />
                    <i
                        className={
                            'vf-cal-bar ' + (bars[i] < 0 ? 'is-neg' : c.to < today ? 'is-fact' : '')
                        }
                        style={{
                            height: Math.max(2, Math.abs(bars[i]) * k),
                            top: zero - Math.max(0, bars[i]) * k,
                        }}
                    />
                </div>
            ))}
            {row(
                'total',
                <button
                    className="vf-cal-toggle"
                    aria-expanded={expanded}
                    onClick={() => setExpanded(!expanded)}
                >
                    Остаток на конец {week ? 'недели' : 'дня'}
                    <i className={'ti ti-chevron-down vf-cal-chev ' + (expanded ? 'is-open' : '')} />
                </button>,
                'bal',
                balances(data.series),
            )}
            {expanded &&
                accountIds.map((id, i) =>
                    row(
                        id,
                        <>
                            <i
                                className="vf-cal-dot"
                                style={{ background: ['#1d4ed8', '#7a2a93', '#1d7a30'][i % 3] }}
                            />
                            {accounts[id]} · {unit(data.accountCurrencies[id])}
                        </>,
                        'acc',
                        balances(data.accountSeries[id], true, data.accountCurrencies[id]),
                    ),
                )}
            {expanded &&
                unassigned.map((currency) =>
                    row('none' + currency, 'Без счёта · ' + unit(currency), 'acc', (c) => {
                        const items = plans.filter((p) => !p.account && p.currency === currency);
                        return (
                            <div key={c.from} className={cell(c) + ' vf-cal-num is-small'}>
                                {['INFLOW', 'OUTFLOW'].map((dir) => {
                                    const v = unassignedFlow(c, dir as Direction, items);
                                    return v === '0.00' ? null : (
                                        <span key={dir}>
                                            {dir === 'INFLOW' ? '+' : '−'}
                                            {compact(v)}
                                        </span>
                                    );
                                })}
                            </div>
                        );
                    }),
                )}
        </>
    );
}

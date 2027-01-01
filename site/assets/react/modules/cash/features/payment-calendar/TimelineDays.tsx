import { shift } from './calendar';
import { PlanList } from './PlanList';
import { dateOf, label, money } from './calendar';
import type { Panel, Plan, Timeline, View } from './calendar';
import type { DragBindings } from './usePlanDrag';

interface Props {
    data: Timeline;
    view: View;
    shown: Plan[];
    from: string;
    write: boolean;
    bind: DragBindings;
    open: (panel: Panel) => void;
}

export function TimelineDays({ data, view, shown, from, write, bind, open }: Props): JSX.Element {
    const { today, unavailableReason } = data;
    const week = view.scale === 'week';
    return (
        <div className="vf-cal-days">
            {Array.from({ length: week ? 56 : 14 }, (_, i) => {
                const d = shift(from, i),
                    items = shown.filter((p) => p.day === d);
                return (
                    <section key={d}>
                        <header>
                            <h3>
                                {label(d, true)}
                                <span className="vf-cal-wd">
                                    {d === today
                                        ? 'сегодня'
                                        : dateOf(d).toLocaleDateString('ru-RU', {
                                              weekday: 'short',
                                              timeZone: 'UTC',
                                          })}
                                </span>
                            </h3>
                            {!unavailableReason && (
                                <span
                                    className={
                                        'vf-cal-day__bal ' + (data.series[d].startsWith('-') ? 'is-neg' : '')
                                    }
                                >
                                    {money(data.series[d], view.currency)}
                                </span>
                            )}
                        </header>
                        {items.length ? (
                            <PlanList
                                {...{ items, data, bind }}
                                select={(plan) => open({ kind: 'detail', plan })}
                            />
                        ) : write && d >= today ? (
                            <button
                                className="btn btn-link"
                                onClick={() => open({ kind: 'form', preset: { date: d } })}
                            >
                                + Добавить операцию
                            </button>
                        ) : (
                            <p>Нет операций</p>
                        )}
                    </section>
                );
            })}
        </div>
    );
}

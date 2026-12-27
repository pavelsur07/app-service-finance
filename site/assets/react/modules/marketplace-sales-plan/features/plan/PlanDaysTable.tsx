import { count, dayMonth, isFailed, money, percent } from '../../shared/format';
import type { FactRow } from '../../shared/types';

export interface PlanDaysTableProps {
    days: readonly FactRow[];
    /** Введённый план по датам; без него таблица — только для чтения. */
    values?: Readonly<Record<string, string>>;
    onChange?: (date: string, qty: string) => void;
}

/** Дни месяца одного листинга: план и факт. */
export function PlanDaysTable({ days, values, onChange }: PlanDaysTableProps): JSX.Element {
    return (
        <table className="table table-sm table-vcenter mb-0">
            <thead>
                <tr>
                    <th scope="col">День</th>
                    <th scope="col" className="text-end" title="Продажи по плану, шт">План, шт</th>
                    <th scope="col" className="text-end" title="Продажи по плану до СПП, ₽">План, ₽</th>
                    <th scope="col" className="text-end" title="Продано по дню заказа, шт">Факт, шт</th>
                    <th scope="col" className="text-end" title="Выполнение плана по шт, %">%</th>
                </tr>
            </thead>
            <tbody>
                {days.map((day) => {
                    const date = day.from ?? '';
                    const { plan, fact, qty_completion: completion } = day.cell;

                    return (
                        <tr key={date}>
                            <td className="text-nowrap">
                                {dayMonth(date)}
                                {day.maturing && <>{' '}<span className="badge bg-azure-lt" title="Заказы ещё выкупают">дозр.</span></>}
                            </td>
                            <td className="text-end">
                                {values !== undefined ? (
                                    <input
                                        className="form-control form-control-sm vf-num"
                                        type="number"
                                        min="0"
                                        step="1"
                                        aria-label={`План на ${day.label}, шт`}
                                        value={values[date] ?? ''}
                                        onChange={(event) => onChange?.(date, event.target.value)}
                                    />
                                ) : plan.qty === 0 ? '—' : count(plan.qty)}
                            </td>
                            <td className="text-end">{plan.qty === 0 ? '—' : money(plan.amount, 0)}</td>
                            <td className="text-end">{count(fact.qty)}</td>
                            <td className={isFailed(completion, day) ? 'text-end text-danger fw-semibold' : 'text-end'}>{percent(completion)}</td>
                        </tr>
                    );
                })}
            </tbody>
        </table>
    );
}

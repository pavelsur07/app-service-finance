import type { DragBindings } from './usePlanDrag';
import { label, money, state, title } from './calendar';
import type { Plan, Timeline } from './calendar';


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
                                {state(p, data.today)}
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

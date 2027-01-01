import { createPortal } from 'react-dom';
import { useDialog } from '@/react/shared/ui/useDialog';
import { label, money, status, statusNames, sum, title } from './calendar';
import type { CalendarProps, Panel, Timeline } from './calendar';
import { batch } from './changes';
import type { Command } from './changes';
import { PlanForm } from './PlanForm';
import { DetailPanel } from './DetailPanel';
import { GapPanel } from './GapPanel';
import { PlanList } from './PlanList';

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
                    <DetailPanel {...a} panel={panel} />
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

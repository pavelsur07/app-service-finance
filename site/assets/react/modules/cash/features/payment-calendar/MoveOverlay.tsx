import { useEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { apiFetch } from '@/api/client';
import { useDialog } from '@/react/shared/ui/useDialog';
import { batch } from './changes';
import { label, money, title } from './calendar';
import { needsConfirmation, offsetLabel } from './drag';
import type { Drag, MoveActions, MovePreview } from './drag.types';

interface Props extends MoveActions {
    drag: Drag;
    cancel: () => void;
}
interface DecisionProps {
    cancel: () => void;
    confirm?: () => void;
    error?: string;
    heading: string;
    preview?: MovePreview;
}
interface ImpactProps {
    effect: MovePreview;
}
function Impact({ effect }: ImpactProps): JSX.Element {
    return (
        <div className="vf-cal-impact">
            <small>Остатки на {label(effect.day, true)} · до и после</small>
            {effect.balances.map((line, i) => (
                <div key={i}>
                    <div>{line.name}</div>
                    <strong>
                        {money(line.before, line.currency)} → {money(line.after, line.currency)}
                    </strong>
                    {line.warning && (
                        <div className="text-danger">
                            Дефицит {label(line.warning.date)} · {money(line.warning.amount, line.currency)}
                        </div>
                    )}
                </div>
            ))}
            {effect.excluded.length > 0 && (
                <div className="text-warning">Оценка компании без {effect.excluded.join(', ')} — нет курса.</div>
            )}
        </div>
    );
}
function Decision({ cancel, confirm, error, heading, preview }: DecisionProps): JSX.Element {
    const ref = useDialog(cancel);
    return (
        <div className="vf-cal-decision">
            <div className="card" role="dialog" aria-modal="true" tabIndex={-1} aria-label="Перенос платежа" ref={ref}>
                <h3>{heading}</h3>
                {error ? (
                    <div role="alert" className="text-danger">
                        {error}
                    </div>
                ) : preview ? (
                    <>
                        <p>
                            {preview.balances.some((line) => line.warning)
                                ? 'Перенос создаст или увеличит кассовый разрыв.'
                                : 'Рублёвая оценка неполная.'}
                        </p>
                        <Impact effect={preview} />
                    </>
                ) : (
                    <span role="status">Проверяем прогноз…</span>
                )}
                <div className="d-flex justify-content-end gap-2 mt-3">
                    <button className="btn" data-autofocus onClick={cancel}>
                        {error ? 'Закрыть' : 'Отмена'}
                    </button>
                    {confirm && (
                        <button className="btn btn-primary" onClick={confirm}>
                            Перенести
                        </button>
                    )}
                </div>
            </div>
        </div>
    );
}
// При смене колонки ключ меняется, запрос для прежней даты отменяется.
export function MoveOverlay({ drag, csrfToken, save, cancel }: Props): JSX.Element {
    const { plan, date, released, x, y, strip } = drag;
    const [effect, setEffect] = useState<MovePreview>();
    const [error, setError] = useState('');
    const sent = useRef(false);
    const heading = title(plan) + ' · ' + money(plan.amount, plan.currency);
    const dates =
        label(plan.date) +
        ' → ' +
        (date ? label(date) + ' (' + offsetLabel(plan.date, date) + ')' : 'Выберите другую дату');
    useEffect(() => {
        if (!date) return;
        const abort = new AbortController();
        const timer = window.setTimeout(() => {
            apiFetch<MovePreview>('/api/cash/payment-calendar/preview', {
                method: 'POST',
                csrfToken,
                signal: abort.signal,
                body: { ...batch('move', [plan], date), drag: true, original: plan.date },
            })
                .then((result) => {
                    if (!abort.signal.aborted) setEffect(result);
                })
                .catch((e) => {
                    if (!abort.signal.aborted)
                        setError(e instanceof Error ? e.message : 'Не удалось получить прогноз.');
                });
        }, 130);
        return () => {
            clearTimeout(timer);
            abort.abort();
        };
    }, [date, csrfToken, plan]);
    const ask =
        effect &&
        needsConfirmation(
            effect.balances.map((line) => line.warning),
            effect.excluded,
        );
    function confirm() {
        if (!date || sent.current) return;
        sent.current = true;
        cancel();
        void save(batch('move', [plan], date), title(plan) + ' · ' + dates);
    }
    useEffect(() => {
        if (released && effect && !ask) confirm();
    });
    const above = y > innerHeight / 2;
    const left = Math.max(8, Math.min(x - 157, window.innerWidth - 322));
    return createPortal(
        <div className="vf-cal">
            {released ? (
                <Decision
                    heading={heading + ' · ' + dates}
                    error={error}
                    preview={effect}
                    cancel={cancel}
                    confirm={ask ? confirm : undefined}
                />
            ) : (
                <div
                    className="vf-cal-drag"
                    role="status"
                    style={{
                        left,
                        top: above ? undefined : Math.min(y + 24, innerHeight - 344),
                        bottom: above ? Math.min(innerHeight - y + 24, innerHeight - 344) : undefined,
                    }}
                >
                    <b>{heading}</b>
                    {strip && (
                        <div className="vf-cal-strip">
                            {strip.map((day, i) => (
                                <span className={i === 2 ? 'active' : ''} key={day}>
                                    {label(day)}
                                </span>
                            ))}
                        </div>
                    )}
                    <strong>{dates}</strong>
                    {error ? (
                        <div className="text-danger">{error}</div>
                    ) : effect ? (
                        <Impact effect={effect} />
                    ) : (
                        date && <div>Проверяем прогноз…</div>
                    )}
                </div>
            )}
        </div>,
        document.body,
    );
}

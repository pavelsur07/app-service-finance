import { useEffect, useState } from 'react';
import { apiFetch } from '@/api/client';
import { columns, settings, serialize } from './calendar';
import type { CalendarProps, Panel, Timeline, View } from './calendar';
import { CalendarView } from './CalendarView';
import './calendar.css';

export function CalendarWidget(props: CalendarProps): JSX.Element {
    const [view, setView] = useState(() => settings(location.search, props.today));
    const [data, setData] = useState<Timeline>();
    const [error, setError] = useState(false);
    const [revision, reload] = useState(0);
    const [panel, open] = useState<Panel>();
    const cols = columns(view);
    const query = new URLSearchParams({ from: cols[0].from, to: cols[cols.length - 1].to });
    view.accounts.forEach((id) => query.append('accounts[]', id));
    const url = '/api/cash/payment-calendar?' + query.toString();
    useEffect(() => {
        const abort = new AbortController();
        setError(false);
        setData(undefined);
        apiFetch<Timeline>(url, { signal: abort.signal })
            .then((response) => {
                if (!abort.signal.aborted) setData(response);
            })
            .catch(() => {
                if (!abort.signal.aborted) setError(true);
            });
        return () => abort.abort();
    }, [url, revision]);
    useEffect(() => {
        const restore = () => {
            setView(settings(location.search, props.today));
            open(undefined);
        };
        window.addEventListener('popstate', restore);
        return () => window.removeEventListener('popstate', restore);
    }, [props.today]);
    function update(changes: Partial<View>) {
        const next = { ...view, ...changes };
        history.pushState(null, '', serialize(next));
        setView(next);
    }
    const add = () => open({ kind: 'form', preset: { date: cols[0].from > props.today ? cols[0].from : props.today } });
    return (
        <div className="vf-cal">
            <div className="vf-ops-head">
                <div className="vf-ops-head__title">
                    <nav aria-label="Путь">
                        <ol className="breadcrumb">
                            <li className="breadcrumb-item">Деньги</li>
                            <li className="breadcrumb-item active">Платёжный календарь</li>
                        </ol>
                    </nav>
                    <h1>Платёжный календарь</h1>
                </div>
                <div className="btn-list">
                    <a href="?view=list" className="btn">
                        Списком
                    </a>
                    {props.canWrite && (
                        <button className="btn btn-primary" onClick={add} disabled={!data}>
                            + Добавить операцию
                        </button>
                    )}
                </div>
            </div>
            {error ? (
                <div role="alert" className="alert alert-danger">
                    Не удалось загрузить календарь. Платежи не изменены.
                    <button className="btn ms-auto" onClick={() => reload(revision + 1)}>
                        Повторить
                    </button>
                </div>
            ) : !data ? (
                <div className="card vf-cal-skel" role="status" aria-label="Загрузка">
                    {Array.from({ length: 6 }, (_, i) => (
                        <i key={i} />
                    ))}
                </div>
            ) : !data.plans.length &&
              !data.foreign &&
              !view.accounts.length &&
              !data.gap &&
              !data.unavailableReason &&
              !location.search ? (
                <div className="card vf-cal-empty">
                    <h2>Пока нет плановых платежей</h2>
                    <p>Добавьте ближайшие поступления и платежи, чтобы увидеть прогноз остатка.</p>
                    {props.canWrite && (
                        <button className="btn btn-primary" onClick={add}>
                            + Добавить операцию
                        </button>
                    )}
                </div>
            ) : (
                <CalendarView {...{ view, update, data, open }} write={props.canWrite} />
            )}
        </div>
    );
}

import { useEffect, useRef, useState } from 'react';
import { DropdownMenu } from '@/react/shared/ui/DropdownMenu';
import { apiFetch } from '@/api/client';
import { columns, settings, serialize } from './calendar';
import type { CalendarProps, Panel, Timeline, View } from './calendar';
import { CalendarView } from './CalendarView';
import { Panels } from './Panels';
import { change, paymentNotice } from './changes';
import type { Command } from './changes';
import { MonthFill } from './MonthFill';
import { Reconciliation } from './Reconciliation';
import './calendar.css';

export function CalendarWidget(props: CalendarProps): JSX.Element {
    const [view, setView] = useState(() => settings(location.search, props.today));
    const [loaded, setData] = useState<{ url: string; data: Timeline; revision: number }>();
    const [error, setError] = useState(false);
    const [revision, reload] = useState(0);
    const [panel, open] = useState<Panel>();
    const [notice, setNotice] = useState<{ text: string; token?: string | null; floating?: boolean }>();
    const [problem, setProblem] = useState('');
    const [dragError, setDragError] = useState(false);
    const [separate, setSeparate] = useState(false);
    const [busy, setBusy] = useState(false);
    const [reconcile, setReconcile] = useState(false);
    const [fill, setFill] = useState(false);
    const sending = useRef(false);
    async function save(command: Command, notice?: string): Promise<void> {
        if (sending.current || !props.canWrite) return;
        sending.current = true;
        setDragError(!!notice);
        setBusy(true);
        setProblem('');
        try {
            const result = await change(command, props.csrfToken);
            setNotice({ text: notice ?? paymentNotice(command.action), token: result.undo, floating: !!notice });
            open(undefined);
            reload((n) => n + 1);
        } catch (e) {
            setProblem(e instanceof Error ? e.message : 'Не удалось сохранить операцию.');
        } finally {
            sending.current = false;
            setBusy(false);
        }
    }
    const refresh = () => {
        open(undefined);
        setProblem('');
        if (!dragError) setNotice(undefined);
        reload((n) => n + 1);
    };
    const cols = columns(view);
    const query = new URLSearchParams({ currency: view.currency, from: cols[0].from, to: cols[cols.length - 1].to });
    view.accounts.forEach((id) => query.append('accounts[]', id));
    const url = '/api/cash/payment-calendar?' + query.toString();
    const data = loaded?.url === url ? loaded.data : undefined;
    useEffect(() => {
        const abort = new AbortController();
        setError(false);
        setData((previous) => (previous?.url === url ? previous : undefined));
        apiFetch<Timeline>(url, { signal: abort.signal })
            .then((response) => {
                if (!abort.signal.aborted) setData({ url, data: response, revision });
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
                    <select
                        className="form-select w-auto"
                        aria-label="Валюта прогноза"
                        value={view.currency}
                        onChange={(e) => update({ currency: e.target.value, accounts: [] })}
                    >
                        <option value="ALL">Все валюты</option>
                        {(data?.currencies ?? [view.currency])
                            .filter((c) => c !== 'ALL')
                            .map((code) => (
                                <option key={code}>{code}</option>
                            ))}
                    </select>
                    {data && (
                        <DropdownMenu
                            label="Курсы ЦБ"
                            buttonClassName="btn dropdown-toggle"
                            panelClassName="vf-cal-rates"
                        >
                            {() => (
                                <div className="p-3">
                                    <strong>Курс за единицу в рублях</strong>
                                    {Object.entries(data.rates)
                                        .filter(([code]) => code !== 'RUB')
                                        .map(([code, r]) => (
                                            <div key={code}>
                                                {code} ·{' '}
                                                {r.rate
                                                    ? Number(r.rate).toLocaleString('ru-RU', {
                                                          maximumFractionDigits: 8,
                                                      }) +
                                                      ' ₽ · ' +
                                                      r.date
                                                    : 'нет курса'}
                                            </div>
                                        ))}
                                    <small>
                                        Для прошлых дней используем курсы на дату. Для прогноза фиксируем курс на
                                        сегодня.
                                    </small>
                                </div>
                            )}
                        </DropdownMenu>
                    )}
                    {props.canWrite && (
                        <button className="btn" disabled={!data || busy} onClick={() => setReconcile(true)}>
                            Сверить с фактом
                        </button>
                    )}
                    {props.canWrite && (
                        <button className="btn" disabled={!data || busy} onClick={() => setFill(true)}>
                            Заполнить месяц
                        </button>
                    )}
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
            {reconcile && props.canWrite && (
                <Reconciliation
                    initial={{ from: cols[0].from, to: cols[cols.length - 1].to }}
                    csrfToken={props.csrfToken}
                    close={() => setReconcile(false)}
                    applied={(count) => {
                        setReconcile(false);
                        refresh();
                        setNotice({ text: 'Сверка завершена. Применено решений — ' + count });
                    }}
                />
            )}
            {fill && props.canWrite && (
                <MonthFill
                    today={props.today}
                    initial={(view.start > props.today ? view.start : props.today).slice(0, 7)}
                    csrfToken={props.csrfToken}
                    close={() => setFill(false)}
                    applied={(result, month) => {
                        setFill(false);
                        setProblem('');
                        update({
                            start: month + '-01',
                            rows: 'articles',
                            scale: 'week',
                            currency: 'ALL',
                            accounts: [],
                            type: 'all',
                            hidePaid: false,
                            onlyMoved: false,
                        });
                        reload((n) => n + 1);
                        setNotice({ text: 'Создано платежей · ' + result.created, token: result.undo });
                    }}
                />
            )}
            {notice && !(problem && dragError) && (
                <div className={'alert alert-success' + (notice.floating ? ' vf-cal-receipt' : '')} role="status">
                    {notice.text}
                    {notice.token && (
                        <button
                            className="btn btn-sm ms-auto"
                            disabled={busy}
                            onClick={() => save({ action: 'undo', token: notice.token ?? undefined })}
                        >
                            Отменить
                        </button>
                    )}
                    <button aria-label="Скрыть" className="btn-close" onClick={() => setNotice(undefined)} />
                </div>
            )}
            {problem && !panel && (
                <div className={'alert alert-danger' + (dragError ? ' vf-cal-receipt' : '')} role="alert">
                    {problem}
                    {dragError && (
                        <button
                            className="btn-close ms-auto"
                            aria-label="Закрыть ошибку"
                            onClick={() => setProblem('')}
                        />
                    )}
                    <button className="btn btn-sm" onClick={refresh}>
                        Обновить
                    </button>
                </div>
            )}
            {panel && data && (
                <Panels
                    {...{ panel, data, props, busy, save }}
                    accounts={view.accounts}
                    open={(next) => {
                        setProblem('');
                        open(next);
                    }}
                    refresh={refresh}
                    error={problem}
                />
            )}
            {error ? (
                <div role="alert" className="alert alert-danger">
                    Не удалось загрузить календарь.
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
              !Object.keys(data.accounts).length &&
              !view.accounts.length &&
              !data.gap &&
              !Object.values(data.accountGaps ?? {}).some(Boolean) &&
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
                <CalendarView
                    {...{ view, update, data, open, save }}
                    csrfToken={props.csrfToken}
                    write={props.canWrite}
                    separate={separate}
                    setSeparate={setSeparate}
                    canMove={!busy && !panel && !fill && !reconcile && loaded?.revision === revision}
                />
            )}
        </div>
    );
}

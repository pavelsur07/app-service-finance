import { useEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { apiFetch } from '@/api/client';
import { useDialog } from '@/react/shared/ui/useDialog';
import { creationKey } from './changes';
import { label, money } from './calendar';
import { selection, moveWeekend, monthEnd } from './monthFill';
import type { Suggestions, Review, Receipt, Suggestion } from './monthFill';
import { FillRow } from './FillRows';
import { FillForecast } from './FillForecast';

interface Props {
    today: string;
    initial: string;
    csrfToken: string;
    close: () => void;
    applied: (result: Receipt, month: string) => void;
}
const url = '/api/cash/payment-calendar/fill';
function message(e: unknown): string {
    return e instanceof Error ? e.message : 'Не удалось получить данные.';
}
const filters = { all: 'Все', OUTFLOW: 'Расходы', INFLOW: 'Поступления', check: 'Проверить', blocked: 'Совпадения' };
export function MonthFill({ today, initial, csrfToken, close, applied }: Props): JSX.Element {
    const [month, setMonth] = useState(initial);
    const [data, setData] = useState<Suggestions>();
    const [expenses, setExpenses] = useState(true);
    const [income, setIncome] = useState(true);
    const [once, setOnce] = useState(false);
    const [weekend, setWeekend] = useState(false);
    const [filter, setFilter] = useState('all');
    const [review, setReview] = useState<Review>();
    const [problem, setProblem] = useState('');
    const [version, reload] = useState(0);
    const [busy, setBusy] = useState(false);
    const sending = useRef(false);
    const request = useRef('');
    const ref = useDialog(() => {
        if (!sending.current) close();
    });
    const from = month === today.slice(0, 7) ? today : month + '-01';
    const items = (data?.items ?? []).filter((i) =>
        i.frequency === 'once' ? once : i.type === 'INFLOW' ? income : expenses,
    );
    const byKey = new Map(items.map((item) => [item.key, item]));
    const shown = items.filter(
        (i) =>
            filter === 'all' ||
            filter === i.type ||
            (filter === 'blocked' && i.blocked) ||
            (filter === 'check' && !i.blocked && (i.type === 'INFLOW' || i.confidence !== 'high' || !i.account)),
    );
    const rows = selection(items).map((r) => (weekend ? { ...r, date: moveWeekend(r.date) } : r));
    function reset(next: string) {
        setProblem('');
        setMonth(next);
        setData(undefined);
        setFilter('all');
        setReview(undefined);
        reload((n) => n + 1);
    }
    useEffect(() => {
        if (!month) return;
        const abort = new AbortController();
        apiFetch<Suggestions>(url, {
            method: 'POST',
            csrfToken,
            signal: abort.signal,
            body: { mode: 'suggest', month },
        })
            .then((result) => {
                if (!abort.signal.aborted) setData(result);
            })
            .catch((e) => {
                if (!abort.signal.aborted) setProblem(message(e));
            });
        return () => abort.abort();
    }, [month, csrfToken, version]);
    function edit(item: Suggestion, patch: Partial<Suggestion>) {
        if (data) setData({ ...data, items: data.items.map((i) => (i === item ? { ...item, ...patch } : i)) });
        setProblem('');
    }
    function back() {
        setReview(undefined);
        setProblem('');
    }
    async function submit() {
        if (sending.current || !rows.length) return;
        sending.current = true;
        setBusy(true);
        setProblem('');
        try {
            if (!review) {
                const effect = await apiFetch<Review>(url, {
                    method: 'POST',
                    csrfToken,
                    body: { mode: 'preview', month, rows },
                });
                request.current = creationKey();
                setReview(effect);
            } else {
                const result = await apiFetch<Receipt>(url, {
                    method: 'POST',
                    csrfToken,
                    body: { mode: 'apply', month, rows, request: request.current, review: review.review },
                });
                applied(result, month);
            }
        } catch (e) {
            setProblem(message(e));
        } finally {
            sending.current = false;
            setBusy(false);
        }
    }
    useEffect(() => {
        ref.current?.querySelector<HTMLElement>('.offcanvas-body')?.scrollTo(0, 0);
    }, [review, ref]);
    return createPortal(
        <div className="vf-cal">
            <div className="offcanvas-backdrop fade show" />
            <div
                className="offcanvas offcanvas-end show vf-cal-panel vf-cal-fill"
                tabIndex={-1}
                role="dialog"
                aria-modal="true"
                aria-label="Заполнить месяц"
                ref={ref}
            >
                <div className="offcanvas-header">
                    <h2 className="offcanvas-title">{review ? 'Проверить прогноз' : 'Заполнить месяц'}</h2>
                    <button className="btn-close" aria-label="Закрыть" data-autofocus disabled={busy} onClick={close} />
                </div>
                <div className="offcanvas-body">
                    {review && data ? (
                        <>
                            <b>
                                {label(from)} — {label(monthEnd(month), true)} {month.slice(0, 4)}
                            </b>
                            <p>
                                Все счета компании. Прогноз охватывает выбранный период. Число создаваемых платежей
                                включает и повторы за его пределами.
                            </p>
                            <FillForecast review={review} accounts={data.accounts} />
                            <h3>Выбрано за месяц · {rows.length}</h3>
                            {rows.map((r) => {
                                const item = byKey.get(r.key);
                                if (!item) return null;
                                return (
                                    <div className="vf-cal-option" key={r.key}>
                                        <strong>
                                            {label(r.date)} · {item.article} · {item.type === 'INFLOW' ? '+' : '−'}
                                            {money(r.amount, item.currency)}
                                        </strong>
                                        <div>
                                            {item.party || item.purpose} ·{' '}
                                            {data.accounts.find((a) => a.id === r.account)?.name ?? 'Без счёта'}
                                        </div>
                                        {r.until && <div>Ежемесячно до {r.until}</div>}
                                    </div>
                                );
                            })}
                        </>
                    ) : (
                        <fieldset disabled={busy}>
                            <label>
                                Месяц
                                <input
                                    type="month"
                                    className="form-control"
                                    value={month}
                                    min={today.slice(0, 7)}
                                    onChange={(e) => reset(e.target.value)}
                                />
                            </label>
                            <p className="mt-2 text-secondary">
                                По операциям ДДС за шесть полных месяцев. Планы и повторы уже учтены. Отмечены только
                                регулярные расходы с высокой уверенностью.
                            </p>
                            {!month ? (
                                <p>Выберите месяц.</p>
                            ) : !data && !problem ? (
                                <p role="status">Подбираем платежи…</p>
                            ) : (
                                data && (
                                    <>
                                        <div className="vf-cal-sources">
                                            <label>
                                                <input
                                                    className="form-check-input me-2"
                                                    type="checkbox"
                                                    checked={expenses}
                                                    onChange={(e) => setExpenses(e.target.checked)}
                                                />
                                                Регулярные расходы
                                            </label>
                                            <label>
                                                <input
                                                    className="form-check-input me-2"
                                                    type="checkbox"
                                                    checked={income}
                                                    onChange={(e) => setIncome(e.target.checked)}
                                                />
                                                Регулярные поступления
                                            </label>
                                            <label>
                                                <input
                                                    className="form-check-input me-2"
                                                    type="checkbox"
                                                    checked={once}
                                                    onChange={(e) => setOnce(e.target.checked)}
                                                />
                                                Разовые за прошлый месяц
                                            </label>
                                            <label>
                                                <input
                                                    className="form-check-input me-2"
                                                    type="checkbox"
                                                    checked={weekend}
                                                    onChange={(e) => setWeekend(e.target.checked)}
                                                />
                                                Перенести выходные на понедельник
                                            </label>
                                        </div>
                                        {weekend && (
                                            <small>
                                                Только в пределах месяца. Для будущих повторов сохранится полученное
                                                число.
                                            </small>
                                        )}
                                        <div className="d-flex justify-content-between align-items-center gap-2 my-3">
                                            <select
                                                aria-label="Фильтр предложений"
                                                className="form-select"
                                                value={filter}
                                                onChange={(e) => setFilter(e.target.value)}
                                            >
                                                {Object.entries(filters).map(([v, name]) => (
                                                    <option key={v} value={v}>
                                                        {name}
                                                    </option>
                                                ))}
                                            </select>
                                            <button className="btn btn-sm" onClick={() => reset(month)}>
                                                Обновить
                                            </button>
                                        </div>
                                        {!shown.length && (
                                            <p>
                                                {items.length
                                                    ? 'По фильтру ничего не найдено.'
                                                    : 'Нет предложений на оставшиеся даты. Проверьте разовые операции и статьи ДДС.'}
                                            </p>
                                        )}
                                        {shown.map((item) => (
                                            <FillRow
                                                {...{ item, weekend, from }}
                                                accounts={data.accounts}
                                                key={item.key}
                                                edit={(patch) => edit(item, patch)}
                                            />
                                        ))}
                                    </>
                                )
                            )}
                        </fieldset>
                    )}
                </div>
                <footer>
                    {problem && (
                        <div className="alert alert-danger" role="alert">
                            {problem}
                            <button className="btn btn-sm ms-auto" disabled={busy} onClick={() => reset(month)}>
                                Обновить подбор
                            </button>
                        </div>
                    )}
                    <div className="d-flex align-items-center justify-content-between gap-2">
                        {review ? (
                            <button className="btn" disabled={busy} onClick={back}>
                                Назад
                            </button>
                        ) : (
                            <span>Выбрано во всех фильтрах · {rows.length}</span>
                        )}
                        <button className="btn btn-primary" disabled={busy || !rows.length} onClick={submit}>
                            {busy ? 'Подождите…' : review ? 'Создать · ' + review.count : 'Проверить прогноз'}
                        </button>
                    </div>
                </footer>
            </div>
        </div>,
        document.body,
    );
}

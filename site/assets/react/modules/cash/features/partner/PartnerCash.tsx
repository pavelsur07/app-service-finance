import { ReferenceField } from '@/react/shared/reference-picker';
import { useEffect, useReducer, useRef, useState } from 'react';
import { flushSync } from 'react-dom';
import { apiFetch } from '@/api/client';
import type { components } from '@/api/schema';
import { Amount } from '@/react/shared/ui/Amount';
import { currencySymbol } from '@/react/shared/format/amount';
import { useResource } from '@/react/shared/lib/useResource';
import { ACCESS_CLOSED, saveFailure } from './saveFailure';
import type { SaveFailure } from './saveFailure';
type Cash = components['schemas']['PartnerCash'];
const fields = {
    moneyAccount: 'Счёт',
    direction: 'Направление',
    cashflowCategory: 'Статья ДДС',
    projectDirection: 'Проект',
    responsibilityCenterId: 'ЦФО',
    counterpartyId: 'Контрагент',
};

/** ДДС клиента. Новый ключ — экран с нуля: после сохранения и после возврата из кеша браузера. */
export function PartnerCash() {
    const [visit, reopen] = useReducer((n: number) => n + 1, 0);
    const [notice, setNotice] = useState<string | null>(null);
    const [away, setAway] = useState(false);
    useEffect(() => {
        // Уходя, убираем операции клиента с экрана: в кеше браузера страница их не хранит.
        const leave = () =>
            flushSync(() => {
                setAway(true);
                setNotice(null);
            });
        const comeBack = () => setAway(false);
        window.addEventListener('pagehide', leave);
        window.addEventListener('pageshow', comeBack);
        return () => {
            window.removeEventListener('pagehide', leave);
            window.removeEventListener('pageshow', comeBack);
        };
    }, []);
    const finish = (text: string | null) => {
        setNotice(text);
        reopen();
    };
    return away ? null : <CashPage key={visit} notice={notice} onSaved={finish} />;
}

interface CashPageProps {
    /** Что сказать о предыдущей отправке. */
    notice: string | null;
    onSaved: (notice: string | null) => void;
}

function CashPage({ notice, onSaved }: CashPageProps) {
    const url = '/api' + location.pathname + location.search;
    const { data, loading, error, denied, notFound, reload } = useResource<Cash>(url);
    const [refs, setRefs] = useState<Record<string, string>>({});
    const [direction, choose] = useState('');
    const [failure, fail] = useState<SaveFailure | null>(null);
    const [busy, lock] = useState(false);
    const pending = useRef(false);
    const page = failure?.closed ? null : data;
    const closed = denied || notFound;
    const form = page?.form;
    const flow = form?.direction.find((c) => c.value === direction)?.flow ?? form?.direction[0]?.flow;
    async function submit(input: FormData) {
        if (!form || pending.current) return;
        if (!refs.moneyAccount) return;
        pending.current = true;
        lock(true);
        fail(null);
        try {
            await apiFetch(url, {
                method: 'POST',
                csrfToken: form.csrf,
                body: { ...Object.fromEntries(input), idempotencyKey: form.key },
            });
            onSaved(null);
        } catch (e) {
            const next = saveFailure(e);
            if (next.recorded) onSaved(next.text);
            else fail(next);
        } finally {
            pending.current = false;
            lock(false);
        }
    }
    return (
        <section className="partners">
            <a href="/partners?view=companies">← К компаниям</a>
            {notice !== null && failure === null && !busy && !closed && (
                <p className="alert alert-warning mt-3" role="alert">
                    {notice}
                </p>
            )}
            {failure && (
                <p className="alert alert-danger mt-3" role="alert">
                    {failure.text}
                </p>
            )}
            {error !== null && !loading && (
                <div className="alert alert-danger mt-3 d-flex align-items-center justify-content-between gap-2" role="alert">
                    <span>{closed ? ACCESS_CLOSED : error}</span>
                    {!closed && (
                        <button type="button" className="btn btn-sm" onClick={reload}>
                            Повторить
                        </button>
                    )}
                </div>
            )}
            {!page ? (
                loading && <p role="status">Загрузка…</p>
            ) : (
                <>
                    <span className="badge bg-blue-lt ms-2">Компания клиента</span>
                    <h1 className="mt-3">
                        {page.client} · {page.company}
                    </h1>
                    <p className="text-secondary">Движение денег · {form ? 'Чтение и ввод' : 'Только чтение'}</p>
                    {form && (
                        <details className="card card-body mb-4" key={form.key}>
                            <summary className="fw-bold">Добавить операцию</summary>
                            <form
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    void submit(new FormData(e.currentTarget));
                                }}
                            >
                                <fieldset disabled={busy} className="vf-reference-grid mt-2">
                                    <label>
                                        Дата
                                        <input
                                            type="date"
                                            className="form-control"
                                            name="occurredAt"
                                            defaultValue={form.date}
                                            required
                                        />
                                    </label>
                                    {(Object.keys(fields) as (keyof typeof fields)[]).map((k) => (
                                        <label key={k}>
                                            {fields[k]}
                                            {k === 'direction' ? (
                                                <select
                                                    name={k}
                                                    className="form-select"
                                                    required
                                                    onChange={(e) => {
                                                        choose(e.target.value);
                                                        setRefs({ ...refs, cashflowCategory: '' });
                                                    }}
                                                >
                                                    {form.direction.map((c) => (
                                                        <option key={c.value} value={c.value} disabled={c.disabled}>
                                                            {c.label}
                                                        </option>
                                                    ))}
                                                </select>
                                            ) : (
                                                <ReferenceField
                                                    name={k}
                                                    items={form[k]
                                                        .filter((c) => k !== 'cashflowCategory' || c.flow === 'both' || c.flow === flow)
                                                        .map((c) => ({
                                                            id: c.value,
                                                            label: c.label,
                                                            disabled: c.disabled,
                                                            hint: c.currency,
                                                        }))}
                                                    value={refs[k] ?? ''}
                                                    placeholder="Не выбрано"
                                                    allLabel="Не выбрано"
                                                    onChange={(id) => setRefs({ ...refs, [k]: id })}
                                                />
                                            )}
                                        </label>
                                    ))}
                                    <label>
                                        Сумма
                                        <input
                                            className="form-control"
                                            type="number"
                                            step="0.01"
                                            min="0.01"
                                            required
                                            name="amount"
                                        />
                                    </label>
                                    <label>
                                        Описание
                                        <input className="form-control" name="description" />
                                    </label>
                                    <div>
                                        <button className="btn btn-primary" disabled={!refs.moneyAccount}>
                                            Сохранить
                                        </button>
                                    </div>
                                </fieldset>
                            </form>
                        </details>
                    )}
                    <div className="card table-responsive">
                        <table className="table table-vcenter">
                            <thead>
                                <tr>
                                    <th>Дата</th>
                                    <th>Счёт</th>
                                    <th>Описание</th>
                                    <th className="text-end">Сумма</th>
                                </tr>
                            </thead>
                            <tbody>
                                {page.items.map((r, i) => (
                                    <tr key={i}>
                                        <td>{r.date}</td>
                                        <td>{r.account}</td>
                                        <td>{r.description}</td>
                                        <td className="text-end text-nowrap">
                                            <Amount
                                                value={String(r.amount)}
                                                signed
                                                negate={r.direction === 'OUTFLOW'}
                                                income={r.direction === 'INFLOW'}
                                                currency={currencySymbol(r.currency)}
                                            />
                                        </td>
                                    </tr>
                                ))}
                                {!page.items.length && (
                                    <tr>
                                        <td colSpan={4}>Операций пока нет</td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    </div>
                    <div className="btn-list mt-3">
                        {page.page > 1 && (
                            <a className="btn" href={'?page=' + (page.page - 1)}>
                                Назад
                            </a>
                        )}
                        {page.more && (
                            <a className="btn" href={'?page=' + (page.page + 1)}>
                                Далее
                            </a>
                        )}
                    </div>
                </>
            )}
        </section>
    );
}

import { useEffect, useRef, useState } from 'react';
import { apiFetch, ApiError } from '@/api/client';
import type { components } from '@/api/schema';
import { Amount } from '@/react/shared/ui/Amount';
import { currencySymbol } from '@/react/shared/format/amount';
type Cash = components['schemas']['PartnerCash'];
const fields = {
    moneyAccount: 'Счёт',
    direction: 'Направление',
    cashflowCategory: 'Статья ДДС',
    projectDirection: 'Проект',
    responsibilityCenterId: 'ЦФО',
    counterpartyId: 'Контрагент',
};
export function PartnerCash() {
    const [page, set] = useState<Cash | null>(null);
    const [direction, choose] = useState('');
    const [revision, bump] = useState(0);
    const [error, fail] = useState('');
    const [busy, lock] = useState(false);
    const pending = useRef(false);
    const url = '/api' + location.pathname + location.search;
    useEffect(() => {
        const request = new AbortController();
        apiFetch<Cash>(url, { signal: request.signal })
            .then((data) => {
                if (!request.signal.aborted) {
                    fail('');
                    set(data);
                    choose(data.form?.direction[0]?.value ?? '');
                }
            })
            .catch(() => {
                if (!request.signal.aborted) {
                    set(null);
                    fail('Доступ закрыт или выбор устарел. Выберите компанию заново.');
                }
            });
        const clear = () => {
            request.abort();
            set(null);
        };
        const restore = (e: PageTransitionEvent) => {
            if (e.persisted) bump((n) => n + 1);
        };
        window.addEventListener('pagehide', clear);
        window.addEventListener('pageshow', restore);
        return () => {
            clear();
            window.removeEventListener('pagehide', clear);
            window.removeEventListener('pageshow', restore);
        };
    }, [url, revision]);
    const form = page?.form;
    const flow = form?.direction.find((c) => c.value === direction)?.flow ?? form?.direction[0]?.flow;
    async function submit(input: FormData) {
        if (!form || pending.current) return;
        pending.current = true;
        lock(true);
        fail('');
        try {
            await apiFetch(url, {
                method: 'POST',
                csrfToken: form.csrf,
                body: { ...Object.fromEntries(input), idempotencyKey: form.key },
            });
            set(null);
            bump((n) => n + 1);
        } catch (e) {
            if (e instanceof ApiError && e.status === 422) fail(e.message);
            else if (e instanceof ApiError && e.status === 0)
                fail('Ответ не получен. Повторите сохранение с тем же ключом.');
            else {
                set(null);
                fail('Доступ изменился. Выберите компанию заново.');
            }
        } finally {
            pending.current = false;
            lock(false);
        }
    }
    return (
        <section className="partners">
            <a href="/partners?view=companies">← К компаниям</a>
            {error && (
                <p className="alert alert-danger mt-3" role="alert">
                    {error}
                </p>
            )}
            {!page ? (
                !error && <p role="status">Загрузка…</p>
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
                                <fieldset disabled={busy} className="row g-3 mt-2">
                                    <label className="col-md-4">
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
                                        <label key={k} className="col-md-4">
                                            {fields[k]}
                                            <select
                                                key={k === 'cashflowCategory' ? flow : k}
                                                onChange={
                                                    k === 'direction' ? (e) => choose(e.target.value) : undefined
                                                }
                                                name={k}
                                                className="form-select"
                                                required={k === 'moneyAccount' || k === 'direction'}
                                            >
                                                {k !== 'direction' && <option value="">Не выбрано</option>}
                                                {form[k]
                                                    .filter(
                                                        (c) =>
                                                            k !== 'cashflowCategory' ||
                                                            c.flow === 'both' ||
                                                            c.flow === flow,
                                                    )
                                                    .map((c) => (
                                                        <option
                                                            key={c.value}
                                                            value={c.value}
                                                            disabled={c.disabled}
                                                        >
                                                            {c.label}
                                                            {c.currency ? ' · ' + c.currency : ''}
                                                        </option>
                                                    ))}
                                            </select>
                                        </label>
                                    ))}
                                    <label className="col-md-4">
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
                                    <label className="col-md-4">
                                        Описание
                                        <input className="form-control" name="description" />
                                    </label>
                                    <div>
                                        <button className="btn btn-primary">Сохранить</button>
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

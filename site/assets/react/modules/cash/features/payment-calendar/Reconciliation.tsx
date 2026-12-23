import { useEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { apiFetch } from '@/api/client';
import { useDialog } from '@/react/shared/ui/useDialog';
import type { Period } from './calendar';
import { defaults, selectPair, totals } from './reconciliation';
import type { Decisions, Row } from './reconciliation';
import { ReconciliationRows } from './ReconciliationRows';

interface Props {
    initial: Period;
    csrfToken: string;
    close: () => void;
    applied: (count: number) => void;
}
const url = '/api/cash/payment-calendar/reconcile';

export function Reconciliation({ initial, csrfToken, close, applied }: Props): JSX.Element {
    const [period, setPeriod] = useState(initial);
    const [revision, refresh] = useState(0);
    const [rows, setRows] = useState<Row[]>();
    const [decisions, setDecisions] = useState<Decisions>({});
    const [problem, setProblem] = useState('');
    const [busy, setBusy] = useState(false);
    const sending = useRef(false);
    const ref = useDialog(() => {
        if (!sending.current) close();
    });
    const valid = period.from && period.to && period.from <= period.to;
    useEffect(() => {
        if (!valid) return;
        const abort = new AbortController();
        apiFetch<{ rows: Row[] }>(url, { method: 'POST', csrfToken, body: period, signal: abort.signal })
            .then(({ rows }) => {
                if (abort.signal.aborted) return;
                setRows(rows);
                setDecisions(defaults(rows));
            })
            .catch((e: unknown) => {
                if (!abort.signal.aborted) setProblem(e instanceof Error ? e.message : 'Не удалось сверить платежи.');
            });
        return () => abort.abort();
    }, [period, revision, valid, csrfToken]);

    function reset(next: Period) {
        setPeriod(next);
        setRows(undefined);
        setProblem('');
        setDecisions({});
        refresh((n) => n + 1);
    }
    const choices = Object.values(decisions);
    const rejected = choices.filter((v) => v === 'reject').length;
    const counts = totals(rows ?? []);
    async function apply(): Promise<void> {
        if (sending.current || !rows || !choices.length || choices.length > 100) return;
        sending.current = true;
        setBusy(true);
        try {
            const result = await apiFetch<{ applied: number }>(url, {
                method: 'POST', csrfToken, body: { ...period, decisions },
            });
            applied(result.applied);
        } catch (e) {
            setProblem(e instanceof Error ? e.message : 'Не удалось применить решения. Обновите сверку.');
        } finally {
            sending.current = false;
            setBusy(false);
        }
    }

    return createPortal(
        <div className="vf-cal">
            <div className="offcanvas-backdrop fade show" />
            <div className="offcanvas offcanvas-end show vf-cal-panel vf-cal-fill" ref={ref} tabIndex={-1}
                role="dialog" aria-modal="true" aria-label="Сверка с фактом">
                <div className="offcanvas-header">
                    <h2 className="offcanvas-title">Сверка с фактом</h2>
                    <button className="btn-close" aria-label="Закрыть" data-autofocus disabled={busy} onClick={close} />
                </div>
                <div className="offcanvas-body">
                    <p>Планы по всем счетам и валютам компании. Суммы и остатки ДДС не изменятся.</p>
                    <div className="vf-cal-reconciliation-row__amounts">
                        {(['from', 'to'] as const).map((field) => (
                            <label key={field}>
                                {field === 'from' ? 'Планы с' : 'По включительно'}
                                <input className="form-control" type="date" disabled={busy} value={period[field]}
                                    onChange={(e) => reset({ ...period, [field]: e.target.value })} />
                            </label>
                        ))}
                    </div>
                    {!valid ? <p role="alert">Укажите начало и конец периода по порядку.</p> : problem ? (
                        <div role="alert" className="alert alert-danger">
                            {problem}
                            <button className="btn btn-sm ms-2" onClick={() => reset(period)}>Обновить сверку</button>
                        </div>
                    ) : !rows ? <p role="status">Ищем операции ДДС…</p> : !rows.length ? (
                        <p role="status">За этот период нет открытых планов.</p>
                    ) : (
                        <>
                            <p role="status">Точные · {counts.exact}　Возможные · {counts.probable}　Спорные · {counts.ambiguous}　Без совпадений · {counts.missing}</p>
                            <p className="text-muted">Заранее выбраны только точные совпадения, до 100 за раз. Один факт можно связать с одним планом.</p>
                            <ReconciliationRows rows={rows} decisions={decisions} disabled={busy}
                                choose={(row, choice) => setDecisions((old) => selectPair(rows, old, row, choice))} />
                        </>
                    )}
                </div>
                <footer>
                    {choices.length > 100 && <div role="alert">За один раз можно применить до 100 решений.</div>}
                    <div className="d-flex flex-wrap align-items-center justify-content-between gap-2">
                        <span>Связать · {choices.length - rejected}　Отклонить · {rejected}</span>
                        <button className="btn btn-primary" onClick={apply}
                            disabled={busy || !!problem || !choices.length || choices.length > 100}>
                            {busy ? 'Сохранение…' : 'Применить сверку'}
                        </button>
                    </div>
                </footer>
            </div>
        </div>, document.body,
    );
}

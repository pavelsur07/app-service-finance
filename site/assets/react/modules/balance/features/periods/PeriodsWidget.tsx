import { useEffect, useRef, useState } from 'react';
import { ApiError, apiFetch } from '@/api/client';
import { useResource } from '@/react/shared/lib/useResource';
import { Modal } from '@/react/shared/ui/Modal';
import { NotStarted } from '../common/PeriodStart';
import { Checks, Months, monthName } from './PeriodsView';
import '../document/document.css';
import '../common/balance-screens.css';
import '../common/extra-screens.css';

export interface PeriodsPageProps { csrfToken: string }
export interface Periods {
    permissions: {manage: boolean; manage_periods: boolean; reopen_periods: boolean};
    initialized: boolean;
    next: string | null;
    last: string | null;
    digits: number;
    symbol: string;
    months: {month: string; closed: boolean; reason: string; author: string | null; time: string | null; id: string | null}[];
}

interface Question { month: string; close: boolean }

export function PeriodsWidget({csrfToken}: PeriodsPageProps): JSX.Element {
    const {data, error, reload, loading} = useResource<Periods>('/api/balance/periods');
    const [dialog, setDialog] = useState<Question | null>(null);
    const [text, setText] = useState('');
    const [retry, setRetry] = useState<{month:string; comment:string} | null>(null);
    const [dialogError, setDialogError] = useState('');
    const [notice, setNotice] = useState('');
    const [failed, setFailed] = useState(false);
    const [busy, setBusy] = useState(false);
    const [revision, refresh] = useState(0);
    const request = useRef<AbortController | null>(null);
    useEffect(() => () => request.current?.abort(), []);
    function ask(question: Question): void {
        setDialogError('');
        setText(question.close && retry?.month === question.month ? retry.comment : '');
        setDialog(question);
    }
    async function save({month, close}: Question): Promise<void> {
        if (request.current) return;
        const controller = new AbortController();
        request.current = controller;
        setBusy(true);
        try {
            await apiFetch('/api/balance/periods/' + month + (close ? '/close' : '/reopen'), {
                method: 'POST', csrfToken, signal: controller.signal, body: close ? {comment:text} : {reason:text},
            });
            setRetry(null);
            setDialog(null);
            reload();
            setFailed(false);
            setNotice(monthName(month) + (close ? ' закрыт.' : ' снова открыт.'));
        } catch (e) {
            if (controller.signal.aborted) return;
            const message = e instanceof Error ? e.message : 'Повторите попытку.';
            if (close && e instanceof ApiError && [409,422].includes(e.status)) {
                setFailed(true);
                setNotice('Месяц не закрыт. ' + message);
                setRetry({month, comment:text});
                setDialog(null);
                refresh(n => n + 1);
                reload();
            } else {
                setDialogError(message);
            }
        } finally {
            request.current = null;
            if (!controller.signal.aborted) setBusy(false);
        }
    }
    if (error) return <div role="alert">{error} <button className="btn" onClick={reload}>Повторить</button></div>;
    if (!data) return <div role="status">Загрузка…</div>;
    if (!data.initialized) return <NotStarted canManage={data.permissions.manage}/>;
    return <>
        {notice && <div role="status" className={failed ? 'alert alert-warning' : 'alert alert-success'}>{notice}</div>}
        {data.next ? <Checks key={data.next + revision} page={data} month={data.next} loading={loading}
            onClose={() => data.next && ask({close:true,month:data.next})} reload={reload}/>
            : <div className="card vf-bx-ok mb-4">Все завершённые месяцы закрыты.</div>}
        <Months page={data} reopen={month => ask({month,close:false})}/>
        {dialog && <Modal busy={busy} title={(dialog.close ? 'Закрыть месяц' : 'Открыть снова') + ' · ' + monthName(dialog.month)}
            onClose={() => setDialog(null)} footer={<>
                <button className="btn" disabled={busy} onClick={() => setDialog(null)}>Отмена</button>
                <button className="btn btn-primary" disabled={busy || (!dialog.close && !text.trim())}
                    onClick={() => void save(dialog)}>{dialog.close ? 'Закрыть месяц' : 'Открыть снова'}</button>
            </>}>
            <p>{dialog.close ? 'Провести документ за этот месяц будет нельзя. Черновики в суммы не входят.' : 'В этом месяце снова можно будет проводить документы.'}</p>
            <label className="form-label" htmlFor="period-note">{dialog.close ? 'Комментарий (необязательно)' : 'Основание'}</label>
            {dialogError && <p className="alert alert-danger" role="alert">{dialogError}</p>}
            <textarea id="period-note" className="form-control" disabled={busy} required={!dialog.close} value={text} onChange={event => setText(event.target.value)}/>
        </Modal>}
    </>;
}

import { useEffect, useRef, useState } from 'react';
import { ApiError, apiFetch } from '@/api/client';
import { useResource } from '@/react/shared/lib/useResource';
import type { PickAccount } from '../common/AccountPicker';
import { NotStarted } from '../common/PeriodStart';
import { toDecimal, formatShort, withSymbol } from '../common/money';
import { PAGES } from '../document/document.api';
import { direction, distribute, signed } from './target';
import { TargetLines } from './TargetLines';
import '../document/document.css';
import '../common/extra-screens.css';
import '../common/balance-screens.css';

export interface TargetPageProps {
    id:string; name:string; side:string; allowNegative:boolean; accounts:PickAccount[];
    initialized:boolean; manage:boolean; canPost:boolean; csrfToken:string; requestKey:string;
    date:string; start:string; today:string; digits:number; symbol:string;
    target:string|null; reason:string; delta:string|null; documentId:string|null; documentVersion:number|null;
    lines:{accountId:string; direction:string; amount:string; name:string; side:string}[];
}

export function TargetWidget(props:TargetPageProps): JSX.Element {
    const {documentId,delta,lines,digits,side} = props;
    if (!props.initialized) return <NotStarted canManage={props.manage}/>;
    if (documentId && delta && lines.some(row => row.direction !== direction(BigInt(delta),side === row.side))) {
        return <div className="card-body"><p>В этом черновике направления выбраны вручную.</p>
            {lines.map(row => <p key={row.accountId}>{row.name} · {row.direction === 'increase' ? '+' : '−'}{formatShort(BigInt(row.amount),digits)} {props.symbol}</p>)}
            <a href={PAGES.document(documentId)}>Открыть документ</a></div>;
    }
    return <TargetForm {...props}/>;
}

function TargetForm(props:TargetPageProps): JSX.Element {
    const {digits,symbol,accounts,side,id,documentId,documentVersion,csrfToken} = props;
    const url = '/api/balance/accounts/' + id + '/target';
    const [date,setDate] = useState(props.date);
    const [target,setTarget] = useState(props.target === null ? '' : toDecimal(BigInt(props.target),digits));
    const [reason,setReason] = useState(props.reason);
    const [rows,setRows] = useState(props.lines.length ? props.lines.map(row => ({accountId:row.accountId,amount:toDecimal(BigInt(row.amount),digits)})) : [{accountId:'',amount:''}]);
    const [error,setError] = useState('');
    const [busy,setBusy] = useState(false);
    const [conflict,setConflict] = useState<'document'|'balance'|null>(null);
    const request = useRef<AbortController|null>(null);
    const key = useRef(props.requestKey);
    useEffect(() => () => request.current?.abort(), []);
    const query = url + '?date=' + encodeURIComponent(date);
    const snapshot = useResource<{initialized:boolean;balance:string;journalVersion:number}>(query);
    const data = snapshot.dataUrl === query && !snapshot.loading ? snapshot.data : null;
    const current = data?.initialized ? BigInt(data.balance) : null;
    const wanted = signed(target,digits);
    const delta = wanted !== null && current !== null ? wanted-current : null;
    const amounts = delta ? distribute(delta,rows.map(r=>r.amount),digits) : null;
    const choices = accounts.filter(a=>a.id !== id && !a.archived);
    const selected = rows.map(r=>choices.find(a=>a.id === r.accountId));
    const disabled = busy || conflict !== null || !amounts || selected.some(a=>!a);
    const money = (amount:bigint):string => withSymbol(formatShort(amount,digits),symbol);
    async function save(post:boolean): Promise<void> {
        if (request.current || disabled || !amounts || !data || !delta || wanted === null) return;
        const controller = new AbortController();
        request.current = controller;
        setBusy(true);
        setError('');
        try {
            const lines = rows.map((row,i)=>({accountId:row.accountId,amount:String(amounts[i]),direction:direction(delta,selected[i]?.side === side)}));
            const saved = await apiFetch<{id:string}>(url,{method:'POST',csrfToken,signal:controller.signal,
                body:{post,date,reason,lines,target:String(wanted),journalVersion:data.journalVersion,requestKey:key.current,documentId,documentVersion}});
            window.location.assign(PAGES.document(saved.id));
        } catch (e) {
            if (controller.signal.aborted) return;
            if (e instanceof ApiError && e.status === 409) {
                if (/ключ/i.test(e.message)) key.current = crypto.randomUUID();
                else setConflict(e.message.includes('Остатки') ? 'balance' : 'document');
            }
            setError(e instanceof Error ? e.message : 'Не удалось сохранить корректировку.');
            request.current = null;
            setBusy(false);
        }
    }
    if (data && !data.initialized) return <NotStarted canManage={props.manage}/>;
    return <div className="vf-docform-grid vf-docform-grid--aside vf-bd">
        <fieldset disabled={busy} className="vf-docform-main border-0 p-0 m-0">
        <section className="card vf-docform-section">
        <div className="card-header"><h2 className="card-title">Каким должен быть остаток</h2></div>
        <div className="card-body">
        <div className="row mb-3"><label className="col-md-5">На конец дня<input className="form-control" type="date" min={props.start} max={props.today} value={date} onChange={e=>{setDate(e.target.value); if (conflict === 'balance') {setConflict(null); setError('');}}}/>
            {snapshot.invalid && <span className="text-danger">Выберите дату в открытом периоде от начала учёта до сегодня.</span>}</label>
            <label className="col-md-7">Правильный остаток, {symbol}<input className="form-control" inputMode="decimal" value={target} onChange={e=>setTarget(e.target.value)}/>
            {target && wanted === null && <span className="text-danger">Проверьте сумму и точность валюты.</span>}</label></div>
        {snapshot.loading && <p role="status">Загрузка…</p>}
        {snapshot.error && !snapshot.invalid && <p role="alert">{snapshot.error} <button className="btn" onClick={snapshot.reload}>Повторить</button></p>}
        {current !== null && <dl className="vf-bx-diff"><div><dt>Сейчас</dt><dd>{money(current)}</dd></div>
            {wanted !== null && delta !== null && <><div><dt>Станет</dt><dd>{money(wanted)}</dd></div><div><dt>Разница</dt><dd>{money(delta)}</dd></div></>}</dl>}
        {delta === 0n && <p>Остаток уже такой, менять нечего</p>}
        {wanted !== null && wanted < 0n && !props.allowNegative && <p className="alert alert-warning">На этом счёте отрицательный остаток запрещён.</p>}
        </div></section>
        <section className="card vf-docform-section">
        <div className="card-header"><div><h2 className="card-title">За счёт чего разница</h2>
            <span className="text-secondary">Актив и пассив должны остаться равны.</span></div></div>
        <div className="card-body"><TargetLines {...{choices,rows,setRows,amounts,delta,side,money}}/></div></section>
        <section className="card vf-docform-section"><label className="card-body">Основание<textarea rows={2} className="form-control" value={reason} onChange={e=>setReason(e.target.value)}/></label>
        </section></fieldset>
        <aside className="vf-docform-aside"><section className="card vf-docform-section">
        <div className="card-header"><h2 className="card-title">Что получится</h2></div>
        <div className="card-body text-break">
        {delta ? <><div className="d-flex justify-content-between gap-2"><span>{props.name}</span><b>{money(delta)}</b></div>
            {selected.map((account,i)=>account && amounts && <div key={account.id} className="d-flex justify-content-between gap-2">
                <span>{account.name}</span><b>{money(direction(delta,account.side === side)==='increase'?amounts[i]:-amounts[i])}</b>
            </div>)}</> : <p>Укажите правильный остаток и выберите второй счёт.</p>}
        <p className="text-secondary mt-2">Остаток изменится после проведения документа.</p>
        {documentId && <a href={PAGES.document(documentId)}>Открыть документ</a>}
        {error && <div role="alert" className="alert alert-warning">{error}</div>}
        {conflict === 'balance' && <button className="btn mb-2" onClick={()=>{snapshot.reload();setConflict(null);setError('');}}>Обновить расчёт</button>}
        </div></section></aside>
        <div className="vf-docform-footer vf-df-footer vf-bd-footer">
            <span>{documentId ? 'Обновление черновика' : 'Новая корректировка'}</span>
            <div className="btn-list">
                <a className="btn" href={documentId ? PAGES.document(documentId) : '/balance/accounts/'+id+'/card'}>Отмена</a>
                <button className="btn" disabled={disabled} onClick={()=>void save(false)}>Сохранить черновик</button>
                {props.canPost && <button className="btn btn-primary" disabled={disabled || !reason.trim()} onClick={()=>void save(true)}>Сохранить и провести</button>}
            </div>
        </div>
    </div>;
}

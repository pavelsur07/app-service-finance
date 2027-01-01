import { useState } from 'react';
import { useResource } from '@/react/shared/lib/useResource';
import { useLeaveGuard } from '@/react/shared/lib/useLeaveGuard';
import { useBalanceSave } from '../common/useBalanceSave';
import { changes, type Rights } from './rights';
import { RightsTable, type Member } from './RightsTable';
import '../common/extra-screens.css';

export interface AccessPageProps {csrfToken:string}
const url = '/api/balance/access';

export function AccessWidget({csrfToken}:AccessPageProps): JSX.Element {
    const {data,error,reload,loading} = useResource<{configured:boolean;members:Member[]}>(url);
    const [edits,setEdits] = useState<Record<string,Rights>>({});
    const [saved,setSaved] = useState(false);
    const mutation = useBalanceSave(csrfToken);
    const pending = changes(data?.members ?? [],edits);
    useLeaveGuard(pending.length>0);
    if (error) return <div role="alert">{error} <button className="btn" onClick={reload}>Повторить</button></div>;
    if (!data) return <div role="status">Загрузка…</div>;
    if (!data.configured) return <p className="card-body">Сначала выберите валюту и дату. <a href="/balance/setup">Начало учёта</a></p>;
    const busy = loading || mutation.busy;
    return <>
        {saved && <div role="status" className="vf-bx-ok">Права сохранены</div>}
        {mutation.error && <div role="alert" className="alert alert-warning">{mutation.error}</div>}
        <RightsTable {...{busy,edits}} members={data.members} change={(id,rights)=>{setSaved(false);setEdits({...edits,[id]:rights});}}/>
        <div className="vf-bx-h"><span>Изменено {pending.length}</span>
            {pending.length>0 && <button className="btn" disabled={busy} onClick={()=>setEdits({})}>Отменить</button>}
            <button disabled={busy || !pending.length} className="btn btn-primary" onClick={()=>void mutation.save(url,{changes:pending},()=>{
                setEdits({});setSaved(true);reload();
            })}>Сохранить</button>
        </div>
    </>;
}

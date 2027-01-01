import { useState,useEffect } from 'react';
import { apiFetch } from '@/api/client';
import { useResource } from '@/react/shared/lib/useResource';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import { useBalanceSave } from '../common/useBalanceSave';
import { query } from '../common/query';
import { NotStarted } from '../common/PeriodStart';
import { read,toSearch,type Overview,type Retry } from './sync';
import { SyncView } from './SyncView';
import '../common/extra-screens.css';
import '../common/balance-screens.css';

export interface SyncPageProps {csrfToken:string}
export function SyncWidget({csrfToken}:SyncPageProps): JSX.Element {
    const {state,navigate}=useUrlState(read,toSearch);
    const url='/api/balance/sync'+query({date:state.date});
    return <SyncScreen key={url} {...{url,state,navigate,csrfToken}}/>;
}

interface Props extends SyncPageProps {
    url:string;state:ReturnType<typeof read>;navigate:(state:ReturnType<typeof read>)=>void;
}
function SyncScreen({url,state,navigate,csrfToken}:Props): JSX.Element {
    const initial=useResource<Overview>(url);
    const [live,setLive]=useState<Overview|null>(null);
    const [warning,warn]=useState('');
    const [notice,notify]=useState('');
    const [revision,refresh]=useState(0);
    const mutation=useBalanceSave<{count:number}>(csrfToken);
    useEffect(()=>{
        if (!initial.data?.initialized) return;
        const controller=new AbortController();
        let running=false;
        async function update():Promise<void> {
            if (document.hidden || running) return;
            running=true;
            try {
                const value=await apiFetch<Overview>(url,{signal:controller.signal});
                if (!controller.signal.aborted) {setLive(value);warn('');}
            } catch {
                if (!controller.signal.aborted) warn('Не удалось обновить данные. Показаны предыдущие результаты.');
            } finally { running=false; }
        }
        if (revision) void update();
        const timer=window.setInterval(()=>void update(),15000);
        const resume=():void=>{void update();};
        document.addEventListener('visibilitychange',resume);
        return ()=>{controller.abort();window.clearInterval(timer);document.removeEventListener('visibilitychange',resume);};
    },[url,initial.data,revision]);
    const data=live ?? initial.data;
    const retry:Retry=(kind,id)=>{
        notify('');
        void mutation.save('/api/balance/sync/retry'+query({date:data?.date ?? ''}),{kind,id},({count})=>{
            notify(count?'В очередь отправлено заданий — '+count:'Нет доступных заданий для повтора');
            refresh(n=>n+1);
        });
    };
    if (initial.error) return <p role="alert">{initial.error} <button className="btn" onClick={initial.reload}>Повторить</button></p>;
    if (!data) return <p role="status">Загрузка…</p>;
    if (!data.initialized) return <NotStarted canManage/>;
    return <>
        <div className="vf-bx-h"><form className="d-flex gap-2 align-items-end" onSubmit={event=>{
                event.preventDefault();
                const date = String(new FormData(event.currentTarget).get('date'));
                navigate({...state,date,page:1});
            }}>
                <label>На дату <input className="form-control" type="date" name="date" required defaultValue={data.date}/></label>
                <button className="btn" type="submit">Показать</button>
            </form>
            <span>Проверено в {data.checked}</span><button className="btn" onClick={()=>refresh(n=>n+1)}>Обновить</button>
        </div>
        {warning && <p role="alert">{warning}</p>}
        {mutation.error && <div role="alert" className="alert alert-warning">{mutation.error}</div>}
        {notice && <p role="status">{notice}</p>}
        <SyncView {...{data,state,navigate,retry}} busy={mutation.busy}/>
    </>;
}

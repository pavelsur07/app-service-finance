import { useState } from 'react';
import { useResource } from '@/react/shared/lib/useResource';
import { useBalanceSave } from '../common/useBalanceSave';
import { SetupSteps, type Setup } from './SetupSteps';
import '../common/extra-screens.css';

export interface SetupPageProps {csrfToken:string}
const url = '/api/balance/setup';
export function SetupWidget({csrfToken}:SetupPageProps): JSX.Element {
    const {data,error,reload,loading} = useResource<Setup>(url);
    const {save,busy,error:failure} = useBalanceSave(csrfToken);
    const [editing,edit] = useState(false);
    const [notice,setNotice] = useState('');
    if (error) return <p role="alert">{error} <button className="btn" onClick={reload}>Повторить</button></p>;
    if (!data) return <p role="status">Загрузка…</p>;
    return <>
        {failure ? <div className="alert alert-warning" role="alert">{failure}</div> : notice && <div className="vf-bx-ok" role="status">{notice}</div>}
        <SetupSteps data={data} busy={busy||loading} editing={editing || !data.configured} edit={edit}
            configure={(currency,startDate)=>void save(url,{currency,startDate},()=>{edit(false); setNotice('Настройки сохранены');reload();})}
            seed={()=>void save(url+'/seed',{},()=>{setNotice('Структура создана');reload();})}/>
    </>;
}

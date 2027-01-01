import { keys, labels, type Rights } from './rights';

export interface Member {
    id:string; email:string; owner:boolean; former:boolean; write:boolean; history:boolean; rights:Rights;
}
interface Props {
    members:Member[]; busy:boolean; edits:Record<string,Rights>; change:(id:string,rights:Rights)=>void;
}
export function RightsTable({members,busy,edits,change}:Props):JSX.Element {
    return <table className="table card-table vf-bx-table vf-bx-rights text-break">
        <thead><tr><th>Участник</th>{keys.map(key=><th key={key}>{labels[key]}</th>)}</tr></thead>
        <tbody>{members.map(member=>{
            const {id,email,owner,former,write,history} = member;
            const rights = edits[id] ?? member.rights;
            return <tr key={id} className={keys.some(key=>rights[key]!==member.rights[key]) ? 'is-new' : undefined}>
                <td>{email}
                    {owner && <div className="vf-bx-sub">Владелец</div>}
                    {former ? <div className="vf-bx-sub">Бывший участник <button className="btn btn-link" disabled={busy} onClick={()=>change(id,{prepare:false,post:false,manage_periods:false,reopen_periods:false})}>Отозвать права</button></div>
                        : !write && <div className="vf-bx-sub">Права не действуют: нет доступа на изменение финансов</div>}
                    {history && <div><a href={'/balance/history/access/'+id}>История</a></div>}
                </td>
                {keys.map(key=><td key={key}><span className="vf-bx-m">{labels[key]}</span>
                    <input type="checkbox" className="form-check-input" aria-label={email+' · '+labels[key]} checked={rights[key]}
                        disabled={busy || owner || former} onChange={e=>change(id,{...rights,[key]:e.target.checked})}/>
                </td>)}
            </tr>;
        })}</tbody>
    </table>;
}

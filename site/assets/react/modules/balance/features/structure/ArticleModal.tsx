import { ReferenceField } from '@/react/shared/reference-picker';
import { useState } from 'react';
import { Modal } from '@/react/shared/ui/Modal';
import { useBalanceSave } from '../common/useBalanceSave';
import type {Article} from './structure.types';
import {groups,locks,type Editor} from './article';

interface Props {items:Article[];editor:Editor;csrfToken:string}
const back=():void=>window.location.assign('/balance/structure/');
export function ArticleModal({items,editor,csrfToken}:Props):JSX.Element {
    const [remove,ask]=useState(false);
    const [parentId,parent]=useState(editor.parent_id ?? '');
    const [side,setSide]=useState(editor.type);
    const [kind,setKind]=useState(editor.kind);
    const [name,setName]=useState(editor.name ?? '');
    const [code,setCode]=useState(editor.code ?? '');
    const [isVisible,show]=useState(editor.is_visible);
    const {save,busy,error,fields}=useBalanceSave(csrfToken);
    const [submittedCode, rememberCode] = useState('');
    const codeError = code === submittedCode ? fields.code : undefined;
    const current=items.find(a=>a.id===editor.id);
    const group=items.find(a=>a.id===parentId);
    const type=group?.type ?? side;
    const locked=locks(editor);
    const url='/api/balance/articles'+(editor.id?'/'+editor.id:'');
    const cancel=():void=>remove?ask(false):back();
    const archive=current?.actions && <form method="post" action={current.actions.archiveUrl}>
        <input type="hidden" name="_token" value={current.actions.archiveToken}/>
        <input type="hidden" name="archive" value={current.archived?'0':'1'}/>
        <button className="btn btn-primary" type="submit">{current.archived?'Вернуть из архива':'Архивировать'}</button>
    </form>;
    const options=groups(items,editor);
    const title=remove ? editor.removal==='blocked'?'Удалить нельзя':editor.removal==='archive'?'Архивировать статью?':'Удалить статью?' : current?'Изменить статью':'Создать статью';
    return <Modal title={title} onClose={cancel} busy={busy} scrollable footer={<>
        {!remove && current && !current.archived && <button className="btn btn-link text-danger me-auto" disabled={busy} onClick={()=>ask(true)}>Удалить</button>}
        <button className="btn" disabled={busy} onClick={cancel}>Отмена</button>
        {remove ? editor.removal==='delete'?<button className="btn btn-danger" disabled={busy} onClick={()=>void save(url+'/delete',{},back)}>Удалить</button>
            : editor.removal==='archive' && archive
            : current?.archived ? archive : <button className="btn btn-primary" disabled={busy || !name.trim()} onClick={()=>{rememberCode(code);void save(url,{parentId,type,kind,name,code,isVisible},back);}}>Сохранить</button>}
    </>}>
        {error && !fields.code && <div role="alert" className="alert alert-warning">{error}</div>}
        {remove ? <p>{editor.removal==='blocked'?'Сначала перенесите действующие счета и вложенные статьи или уберите их в архив.'
            :editor.removal==='archive'?'В статье есть архивные записи или она использовалась в документах. Её можно убрать в архив.'
                :'Статья «'+name+'» будет удалена.'}</p> :
            <fieldset disabled={busy || current?.archived} className="border-0 p-0 m-0">
                <label className="form-label">Название<input className="form-control" value={name} maxLength={255} required onChange={e=>setName(e.target.value)}/></label>
                <label className="form-label" htmlFor="balance-group">Группа</label>
                <ReferenceField
                    tree dictionary="balanceGroups" buttonProps={{id: 'balance-group'}} disabled={locked.group}
                    items={options.map(item => ({
                        ...item, name: item.parentId ? item.name : (item.type === 'asset' ? 'Актив' : 'Пассив') + ' · ' + item.name,
                    }))}
                    placeholder="Верхний уровень" allLabel="Верхний уровень"
                    value={parentId} label={group?.name} onChange={id => { setSide(type); parent(id); }}
                />
                <div className="form-label">Сторона</div>
                <div className="vf-bx-seg btn-group mb-3">{(['asset','passive'] as const).map(value=>
                    <button className={type===value?'btn btn-primary':'btn'} aria-pressed={type===value} key={value} disabled={!!parentId || locked.classification} onClick={()=>setSide(value)}>{value==='asset'?'Актив':'Пассив'}</button>)}</div>
                <div className="form-label">Что внутри</div>
                <div className="vf-bx-seg btn-group mb-3">{(['article','group'] as const).map(value=>
                    <button className={kind===value?'btn btn-primary':'btn'} aria-pressed={kind===value} key={value} disabled={locked.classification} onClick={()=>setKind(value)}>{value==='article'?'Статья со счетами':'Группа статей'}</button>)}</div>
                {locked.classification && <p className="text-muted">{editor.posted?'В статье есть проведённые документы.':'Статья не пуста или в архиве.'}</p>}
                <label className="form-label">Код (необязательно)<input className="form-control" value={code} maxLength={64}
                    aria-invalid={!!codeError} aria-describedby={codeError ? 'article-code-error' : undefined}
                    onChange={e=>setCode(e.target.value)}/></label>
                {codeError && <p id="article-code-error" className="text-danger" role="alert">{codeError}</p>}
                <label className="form-check"><input className="form-check-input" type="checkbox" checked={isVisible} onChange={e=>show(e.target.checked)}/>Показывать в балансе</label>
            </fieldset>}
        {current && <a href={'/balance/history/article/'+current.id}>История</a>}
    </Modal>;
}

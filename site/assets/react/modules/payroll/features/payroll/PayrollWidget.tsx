import { useEffect, useRef, useState } from 'react';
import { apiFetch, ApiError } from '@/api/client';
import { Amount } from '@/react/shared/ui/Amount';
import { Modal } from '@/react/shared/ui/Modal';
import { Allocation, Decimal } from './Allocation';
import { PayrollView } from './PayrollView';
import type { Employee, Line, PayrollProps } from './payroll.types';

export function PayrollWidget(props: PayrollProps): JSX.Element {
    const {employees, sheet, staffTab, month, choices, newId, defaultProject} = props;
    const [lines, setLines] = useState(sheet.lines);
    const [editing, edit] = useState<Employee | null>(null);
    const [confirm, setConfirm] = useState<'post' | 'cancel' | null>(null);
    const [reviewed, setReviewed] = useState(false);
    const [error, setError] = useState('');
    const [busy, setBusy] = useState(false);
    const active = useRef<AbortController | null>(null);
    const dirty = lines !== sheet.lines;
    useEffect(() => () => active.current?.abort(), []);
    useEffect(() => {
        if (busy || (!dirty && !editing)) return;
        const warn = (event: BeforeUnloadEvent): void => event.preventDefault();
        window.addEventListener('beforeunload', warn);
        return () => window.removeEventListener('beforeunload', warn);
    }, [dirty, busy, editing]);

    const close = (): void => { edit(null); setConfirm(null); setError(''); };
    const send = async (intent: string): Promise<void> => {
        if (active.current) return;
        const controller = new AbortController();
        active.current = controller;
        setBusy(true);
        setError('');
        try {
            await apiFetch<void>('/payroll/change', {
                method:'POST', csrfToken:props.csrf, signal:controller.signal,
                body:{intent, month, version:staffTab ? editing?.version : sheet.version,
                    employee:staffTab ? editing : undefined, lines:intent === 'save' ? lines : undefined,
                    reviewed:reviewed ? props.reviewKey : undefined},
            });
            window.location.reload();
        } catch (reason) {
            if (controller.signal.aborted) return;
            setError(reason instanceof ApiError ? reason.message : 'Не удалось сохранить изменения.');
            active.current = null;
            setBusy(false);
        }
    };
    const blank: Employee = {id:newId, name:'', position:'', fixed:'0', category:'', center:'', bonus:'0',
        shares:{[defaultProject ?? '']:'100'}, bonuses:{}, archived:false, version:0};
    const update = (patch: Partial<Line>): void => { if (editing) edit({...editing,...patch}); };
    const apply = (): void => {
        if (!editing) return;
        if (staffTab) { void send('employee'); return; }
        setLines(lines.map(line => line.id === editing.id ? editing : line));
        close();
    };
    const alert = error && <div role="alert" className="alert alert-danger">{error}</div>;
    const posting = confirm === 'post';
    return <>
        <div className="vf-page-head">
            <div className="vf-page-head__title"><h1>Заработная плата</h1></div>
            {staffTab ? <button className="btn btn-primary" onClick={() => edit(blank)}>Добавить сотрудника</button> :
                <form action="/payroll" className="d-flex gap-2 flex-wrap" onSubmit={event => {
                    const value = new FormData(event.currentTarget).get('month');
                    if (value === month || typeof value !== 'string' || !/^[1-9]\d{3}-(0[1-9]|1[0-2])$/.test(value)) event.preventDefault();
                }}>
                    <input className="form-control w-auto" type="month" name="month" aria-label="Месяц начисления" defaultValue={month}
                        required min="1000-01" max="9999-12" placeholder="ГГГГ-ММ" pattern="[1-9][0-9]{3}-(0[1-9]|1[0-2])" />
                    <button className="btn" type="submit">Показать</button>
                </form>}
        </div>
        <nav className="nav nav-tabs mb-3">
            <a className={'nav-link' + (staffTab ? '' : ' active')} href={'/payroll?month=' + month}>Начисления</a>
            <a className={'nav-link' + (staffTab ? ' active' : '')} href={'/payroll?tab=employees&month=' + month}>Сотрудники</a>
        </nav>
        {!editing && !confirm && alert}
        {staffTab ? <div className="card vf-card">
            {!employees.length ? <p className="card-body">Добавьте первого сотрудника и укажите его ежемесячный фикс.</p> :
                <div className="table-responsive"><table className="table table-vcenter">
                    <thead><tr><th>Сотрудник</th><th>Статья ОПиУ</th><th>Фикс, ₽</th><th>Проекты</th><th>Статус</th></tr></thead>
                    <tbody>{employees.map(person => <tr key={person.id}>
                        <td><button className="btn btn-link p-0" onClick={() => edit(person)}>{person.name}</button><div className="text-secondary">{person.position}</div></td>
                        <td>{choices.categories[person.category] ?? 'Выберите статью'}</td>
                        <td><Amount value={person.fixed} /></td>
                        <td>{Object.entries(person.shares).map(([id, value]) => <div key={id}>{choices.projects[id] ?? 'Проект недоступен'} · {value}%</div>)}</td>
                        <td>{person.archived ? 'В архиве' : 'Активен'}</td>
                    </tr>)}</tbody>
                </table></div>}
        </div> : <PayrollView {...props} lines={lines} change={setLines} dirty={dirty} busy={busy} save={() => void send('save')}
            edit={line => edit({...line, archived:false, version:0})} confirm={setConfirm} />}
        {editing && <Modal scrollable busy={busy} title={staffTab ? 'Карточка сотрудника' : editing.name} onClose={close}
            footer={<><button className="btn" disabled={busy} onClick={close}>Отмена</button>
                <button className="btn btn-primary" disabled={busy} onClick={apply}>{staffTab ? 'Сохранить сотрудника' : 'Применить к месяцу'}</button></>}>
            {alert}
            {staffTab && <>
                <label className="form-label">Имя сотрудника<input className="form-control" maxLength={160} value={editing.name} onChange={e => update({name:e.target.value})} /></label>
                <label className="form-label">Должность<input className="form-control" maxLength={160} value={editing.position} onChange={e => update({position:e.target.value})} /></label>
                <label className="form-label">Фикс, ₽<Decimal label="Фикс" value={editing.fixed} onChange={fixed => update({fixed})} /></label>
            </>}
            <Allocation line={editing} choices={choices} monthly={!staffTab} update={update} />
            {staffTab && editing.version > 0 && <label className="form-check">
                <input className="form-check-input" type="checkbox" checked={editing.archived} onChange={e => edit({...editing, archived:e.target.checked})} />
                В архиве · исключить из новых ведомостей
            </label>}
        </Modal>}
        {confirm && <Modal scrollable busy={busy} title={posting ? 'Начислить зарплату?' : 'Отменить начисление?'} onClose={close}
            footer={<><button className="btn" disabled={busy} onClick={close}>Назад</button>
                <button className="btn btn-primary" disabled={busy || (posting && props.previous.length > 0 && !reviewed)}
                    onClick={() => void send(confirm)}>{posting ? 'Начислить' : 'Вернуть в черновик'}</button></>}>
            {alert}
            <p>{posting ? 'Будет создан документ ОПиУ на последний день месяца.' : 'Расход будет снят с ОПиУ. Предыдущая версия сохранится в истории.'}</p>
            {posting && <>
                <p>Проверьте, что выплаты учитываются только в <a href={props.cashUrl} target="_blank" rel="noreferrer">ДДС</a>, в том числе по вашим статьям.</p>
                {props.previous.length > 0 && <>
                    <h3>Зарплатные расходы из ДДС</h3>
                    {props.previous.map(d => <div key={d.id}><a target="_blank" rel="noreferrer" href={'/documents/' + d.id}>{d.day} · <Amount value={d.amount} currency={d.currency} /></a></div>)}
                    <label className="form-check mt-3"><input type="checkbox" className="form-check-input" checked={reviewed} onChange={e => setReviewed(e.target.checked)} />
                        Проверил документы за все периоды. Повторного расхода нет.</label>
                </>}
            </>}
        </Modal>}
    </>;
}

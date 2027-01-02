import { PageHeader } from '@/react/shared/ui/PageHeader';
import { useEffect, useRef, useState } from 'react';
import { apiFetch, ApiError } from '@/api/client';
import { Amount } from '@/react/shared/ui/Amount';
import { Modal } from '@/react/shared/ui/Modal';
import { Allocation, Decimal } from './Allocation';
import { PayrollTabs } from './PayrollTabs';
import { StaffView } from './StaffView';
import { PayrollView } from './PayrollView';
import type { Employee, Line, PayrollProps } from './payroll.types';

export function PayrollWidget(props: PayrollProps): JSX.Element {
    const {employees, sheet, staffTab, month, choices, newId} = props;
    const [lines, setLines] = useState(sheet.lines);
    const [editing, edit] = useState<Employee | null>(null);
    const [confirm, setConfirm] = useState<'post' | 'cancel' | null>(null);
    const [reviewed, setReviewed] = useState(false);
    const [fields, setFields] = useState<Readonly<Record<string, string>>>({});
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

    const close = (): void => { edit(null); setConfirm(null); setReviewed(false); setError(''); };
    const send = async (intent: string): Promise<void> => {
        if (active.current) return;
        const controller = new AbortController();
        active.current = controller;
        setBusy(true);
        setError('');
        setFields({});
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
            if (reason instanceof ApiError && reason.fields) setFields(reason.fields);
            setError(reason instanceof ApiError ? reason.message : 'Не удалось сохранить изменения.');
            active.current = null;
            setBusy(false);
        }
    };
    const blank: Employee = {id:newId, name:'', position:'', fixed:'0', category:'', center:'', bonus:'0',
        shares:{'':'100'}, bonuses:{}, archived:false, version:0};
    const update = (patch: Partial<Line>): void => { if (editing) edit({...editing,...patch}); };
    const apply = (): void => {
        if (!editing) return;
        if ('' in editing.shares || '' in editing.bonuses) {
            setError('Выберите проект для каждой строки распределения.');
            return;
        }
        if (staffTab) { void send('employee'); return; }
        setLines(lines.map(line => line.id === editing.id ? editing : line));
        close();
    };
    const alert = error && <div role="alert" className="alert alert-danger">{error}</div>;
    const posting = confirm === 'post';
    return <>
        <PageHeader
            breadcrumbs={['Доходы и расходы', 'Заработная плата']}
            title="Заработная плата"
            lead={staffTab
                ? 'Задайте фикс, статью ОПиУ и доли проектов для заполнения новых ведомостей.'
                : 'Заполните ведомость, укажите премии и проверьте расходы по проектам перед начислением в ОПиУ.'}
        >
            {!staffTab && !dirty && !!sheet.summary.operations?.length && <div className="btn-list d-print-none">
                <a className="btn" href="#payroll-projects"><i className="ti ti-arrow-down me-1" aria-hidden="true" />
                    {sheet.document ? 'К расходам по проектам' : 'К предпросмотру ОПиУ'}
                </a>
            </div>}
            {staffTab && employees.length > 0 && <div className="btn-list d-print-none">
                <button className="btn btn-primary" onClick={() => edit(blank)}>
                    <i className="ti ti-plus me-1" aria-hidden="true" />Добавить сотрудника
                </button>
            </div>}
        </PageHeader>
        {!editing && !confirm && alert}
        {staffTab ? <div className="card cashflow-ops vf-ops mb-4">
            <PayrollTabs {...props} />
            <StaffView employees={employees} choices={choices} month={month} edit={edit} create={() => edit(blank)} />
        </div> : <PayrollView {...props} fields={fields} lines={lines} change={setLines} dirty={dirty} busy={busy} save={() => void send('save')}
            edit={line => edit({...line, archived:false, version:0})} confirm={setConfirm} />}
        {editing && <Modal scrollable busy={busy} title={staffTab ? (editing.version ? 'Карточка сотрудника' : 'Новый сотрудник') : 'Распределение · ' + editing.name} onClose={close}
            footer={<><button className="btn" disabled={busy} onClick={close}>Отмена</button>
                <button className="btn btn-primary" disabled={busy} onClick={apply}>{staffTab ? 'Сохранить сотрудника' : 'Применить к месяцу'}</button></>}>
            {alert}
            {staffTab && <>
                <label className="form-label mb-3">Имя сотрудника<input className="form-control" maxLength={160} value={editing.name} onChange={e => update({name:e.target.value})} /></label>
                <label className="form-label mb-3">Должность<input className="form-control" maxLength={160} value={editing.position} onChange={e => update({position:e.target.value})} /></label>
                <label className="form-label mb-3">Фикс, ₽<Decimal label="Фикс" value={editing.fixed} onChange={fixed => update({fixed})} /></label>
            </>}
            <Allocation fields={fields} line={editing} choices={choices} monthly={!staffTab} update={update} />
            {staffTab && editing.version > 0 && <label className="form-check">
                <input className="form-check-input" type="checkbox" checked={editing.archived} onChange={e => edit({...editing, archived:e.target.checked})} />
                В архиве · исключить из новых ведомостей
            </label>}
        </Modal>}
        {confirm && <Modal scrollable busy={busy} title={posting ? 'Начислить зарплату?' : 'Отменить начисление?'} onClose={close}
            footer={<><button className="btn" disabled={busy} onClick={close}>Назад</button>
                <button className={posting ? "btn btn-primary" : "btn btn-danger"} disabled={busy || (posting && props.previous.length > 0 && !reviewed)}
                    onClick={() => void send(confirm)}>{posting ? 'Начислить' : 'Вернуть в черновик'}</button></>}>
            {alert}
            <p className="fw-semibold">Ведомость · {month.split('-').reverse().join('.')}</p>
            <p>{posting ? 'Будет создан документ ОПиУ на последний день месяца.' : 'Расход будет снят с ОПиУ. Предыдущая версия сохранится в истории.'}</p>
            {posting && <>
                <p>Проверьте, что выплаты учитываются только в <a href={props.cashUrl} target="_blank" rel="noreferrer">ДДС</a>, в том числе по вашим статьям.</p>
                {props.previous.length > 0 && <>
                    <h3 className="h4">Зарплатные расходы из ДДС</h3>
                    {props.previous.map(d => <div key={d.id}><a target="_blank" rel="noreferrer" href={'/documents/' + d.id}>{d.day} · <Amount value={d.amount} currency={d.currency} /></a></div>)}
                    <label className="form-check mt-3"><input type="checkbox" className="form-check-input" checked={reviewed} onChange={e => setReviewed(e.target.checked)} />
                        Проверил документы за все периоды. Повторного расхода нет.</label>
                </>}
            </>}
        </Modal>}
    </>;
}

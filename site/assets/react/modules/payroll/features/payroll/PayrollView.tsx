import { Amount } from '@/react/shared/ui/Amount';
import { PayrollTabs } from './PayrollTabs';
import { Decimal } from './Allocation';
import { add, byProject } from './summary';
import type { Line, PayrollProps } from './payroll.types';

interface ViewProps extends PayrollProps {
    lines: Line[];
    change: (lines: Line[]) => void;
    edit: (line: Line) => void;
    save: () => void;
    confirm: (intent: 'post' | 'cancel') => void;
    dirty: boolean;
    busy: boolean;
}

export function PayrollView({lines, sheet, choices, historical, history, employees, month, change, edit, save, confirm, dirty, busy}: ViewProps): JSX.Element {
    const posted = sheet.document !== null;
    const locked = posted || historical || busy;
    const selected = new Set(lines.map(line => line.id));
    const remaining = employees.filter(person => !person.archived && !selected.has(person.id));
    const total = (key: 'fixed' | 'bonus'): string => lines.reduce((sum, line) => add(sum, line[key]), '0');
    const fixed = total('fixed');
    const bonus = total('bonus');
    const projects = byProject(sheet.summary.operations ?? []);
    const update = (line: Line, patch: Partial<Line>): void => change(lines.map(row => row.id === line.id ? {...row, ...patch} : row));
    return <>
        <div className="card cashflow-ops vf-ops mb-4">
            <PayrollTabs staffTab={false} month={month} />
            <div className="card-header flex-wrap gap-2">
                <h2 className="card-title">Ведомость · {month.split('-').reverse().join('.')}</h2>
                <span className={'badge ' + (posted ? 'bg-green-lt' : 'bg-secondary-lt')}>{posted ? 'Начислено' : 'Черновик'}</span>
                {historical && <a className="ms-auto" href={'/payroll?month=' + month}>Вернуться к текущей версии</a>}
                {!historical && (posted ? <a className="ms-auto" href={'/documents/' + sheet.document}>Документ ОПиУ →</a> :
                    <button className="btn ms-auto" disabled={busy || !remaining.length} onClick={() => change([...lines, ...remaining])}>
                        {lines.length ? 'Добавить недостающих' : 'Заполнить по сотрудникам'}
                    </button>)}
            </div>
            <div className="card-body row g-3">
                <div className="col-6 col-md-3"><div className="subheader">Сотрудники</div><div className="h2 mb-0">{lines.length}</div></div>
                {([['Фикс',fixed],['Премии',bonus],['Всего',add(fixed,bonus)]]).map(([label, amount]) =>
                    <div className="col-6 col-md-3" key={label}><div className="subheader">{label}</div><div className="h2 mb-0"><Amount value={amount} currency="₽" /></div></div>)}
            </div>
            {lines.length === 0 ? <div className="card-body text-secondary">
                {historical ? 'В этой версии нет начислений.' : !remaining.length ?
                    <a href={'/payroll?tab=employees&month=' + month}>Добавьте активных сотрудников в справочник</a> :
                    'Заполните ведомость по сотрудникам. Фикс и проекты загрузятся из карточек, премии можно указать вручную.'}
            </div> : <div className="table-responsive">
                <table className="table table-vcenter">
                    <thead><tr><th>Сотрудник</th><th className="text-end">Фикс, ₽</th><th className="text-end">Премия, ₽</th>
                        <th className="text-end">Итого, ₽</th><th>Распределение</th>{!locked && <th />}</tr></thead>
                    <tbody>{lines.map(line => {
                        const allocation = <>
                            {Object.entries(line.shares).map(([id, value]) => <div key={id}>{choices.projects[id] ?? 'Выберите проект'} · {value}%</div>)}
                            {Object.entries(line.bonuses).map(([id, value]) => <div key={id}>Премия · {choices.projects[id]} · {value} ₽</div>)}
                        </>;
                        return <tr key={line.id}>
                            <td><strong>{line.name}</strong><div className="text-secondary small">{choices.categories[line.category] ?? 'Статья недоступна'}
                                {line.center && ' · ' + (choices.centers[line.center] ?? 'ЦФО недоступен')}</div></td>
                            {(['fixed','bonus'] as const).map(key => <td className="text-end" key={key}>
                                {locked ? <Amount value={line[key]} /> : <Decimal label={line.name + (key === 'fixed' ? ' фикс' : ' премия')}
                                    value={line[key]} onChange={value => update(line, {[key]:value})} />}
                            </td>)}
                            <td className="text-end"><Amount value={add(line.fixed,line.bonus)} /></td>
                            <td>{locked ? allocation : <button className="btn btn-link text-start p-0" onClick={() => edit(line)}><span>{allocation}</span></button>}</td>
                            {!locked && <td><button className="btn btn-ghost-secondary" aria-label={'Убрать из ведомости ' + line.name}
                                onClick={() => change(lines.filter(row => row.id !== line.id))}>×</button></td>}
                        </tr>;
                    })}</tbody>
                </table>
            </div>}
            {!locked && <div className="card-footer d-flex gap-2 flex-wrap align-items-center">
                {remaining.length > 0 && <select className="form-select w-auto" aria-label="Добавить сотрудника" value=""
                    onChange={event => {
                        const person = remaining.find(p => p.id === event.target.value);
                        if (person) change([...lines, person]);
                    }}>
                    <option value="">+ Добавить сотрудника</option>
                    {remaining.map(person => <option value={person.id} key={person.id}>{person.name}</option>)}
                </select>}
                {dirty && <span className="text-secondary">Есть несохранённые изменения</span>}
                <button className="btn btn-primary ms-auto" disabled={!dirty} onClick={save}>Сохранить и проверить</button>
            </div>}
        </div>
        {!dirty && Object.keys(projects).length > 0 && <section className="card vf-card mb-3">
            <div className="card-header"><h2 className="card-title">{posted ? 'Расходы по проектам' : 'Предпросмотр ОПиУ'}</h2></div>
            <div className="table-responsive"><table className="table table-vcenter">
                <thead><tr><th>Проект</th><th className="text-end">Фикс, ₽</th><th className="text-end">Премии, ₽</th><th className="text-end">Всего, ₽</th></tr></thead>
                <tbody>{Object.entries(projects).map(([id, row]) => <tr key={id}><td>{choices.projects[id] ?? 'Проект недоступен'}</td>
                    {[row.fixed,row.bonus,add(row.fixed,row.bonus)].map((value,index) => <td className="text-end" key={index}><Amount value={value} /></td>)}</tr>)}</tbody>
            </table></div>
            {!historical && <div className="card-footer text-end">
                <button className={posted ? 'btn btn-outline-danger' : 'btn btn-primary'} disabled={busy} onClick={() => confirm(posted ? 'cancel' : 'post')}>
                    {posted ? 'Отменить начисление' : 'Начислить ЗП'}
                </button>
            </div>}
        </section>}
        {history.length > 0 && <details className="card vf-card p-3">
            <summary>История изменений · {history.length}</summary>
            {history.map(row => <div key={row.version} className="mt-2">
                <a href={'/payroll?month=' + month + '&revision=' + row.version}>Версия {row.version} · {row.created_at} UTC</a>
                {' · '}{row.document_id ? 'Начислено' : 'Черновик'} · <Amount value={row.total} currency="₽" />
            </div>)}
        </details>}
    </>;
}

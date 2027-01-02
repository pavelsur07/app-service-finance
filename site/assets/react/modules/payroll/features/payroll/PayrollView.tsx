import { ReferenceField } from '@/react/shared/reference-picker';
import { EmptyState, EmptyHint } from '@/react/shared/ui/EmptyState';
import { Amount } from '@/react/shared/ui/Amount';
import { PayrollTabs } from './PayrollTabs';
import { Decimal } from './Allocation';
import { add, byProject } from './summary';
import type { Line, PayrollProps } from './payroll.types';
import styles from './Payroll.module.css';

interface ViewProps extends PayrollProps {
    lines: Line[];
    fields: Readonly<Record<string, string>>;
    change: (lines: Line[]) => void;
    edit: (line: Line) => void;
    save: () => void;
    confirm: (intent: 'post' | 'cancel') => void;
    dirty: boolean;
    busy: boolean;
}

const table = 'table card-table table-vcenter vf-ops-table ' + styles.rows;

export function PayrollView({lines, fields, sheet, choices, historical, history, employees, month, change, edit, save, confirm, dirty, busy}: ViewProps): JSX.Element {
    const posted = sheet.document !== null;
    const locked = posted || historical || busy;
    const saved = new Map(sheet.lines.map(line => [line.id, line]));
    const groups = new Set(choices.projectTree?.filter(p => p.selectable === false).map(p => p.id));
    const selected = new Set(lines.map(line => line.id));
    const remaining = employees.filter(person => !person.archived && !selected.has(person.id));
    const total = (key: 'fixed' | 'bonus'): string => lines.reduce((sum, line) => add(sum, line[key]), '0');
    const fixed = total('fixed');
    const bonus = total('bonus');
    const projects = byProject(sheet.summary.operations ?? []);
    const update = (line: Line, patch: Partial<Line>): void => change(lines.map(row => row.id === line.id ? {...row, ...patch} : row));
    const fill = <button className={lines.length ? 'btn' : 'btn btn-primary'} disabled={busy} onClick={() => change([...lines, ...remaining])}>
        <i className="ti ti-users-plus me-1" aria-hidden="true" />
        {lines.length ? 'Добавить недостающих' : 'Заполнить по сотрудникам'}
    </button>;

    return <>
        <div className="card cashflow-ops vf-ops mb-4" aria-busy={busy}>
            <PayrollTabs staffTab={false} month={month} />
            <div className="vf-ops-filterbar d-print-none">
                <div className="vf-ops-filterbar__row">
                    <form action="/payroll" className="d-flex gap-2 flex-wrap" onSubmit={event => {
                        const value = new FormData(event.currentTarget).get('month');
                        if (value === month || typeof value !== 'string' || !/^[1-9]\d{3}-(0[1-9]|1[0-2])$/.test(value)) event.preventDefault();
                    }}>
                        <input className="form-control w-auto" type="month" name="month" aria-label="Месяц начисления" defaultValue={month}
                            required min="1000-01" max="9999-12" placeholder="ГГГГ-ММ" pattern="[1-9][0-9]{3}-(0[1-9]|1[0-2])" />
                        <button className="btn" type="submit" disabled={busy}>Показать</button>
                    </form>
                    <span className="vf-ops-filterbar__spacer" />
                    {historical ? <a className="btn" href={'/payroll?month=' + month}>Вернуться к текущей версии</a> :
                        posted ? <a className="btn" href={'/documents/' + sheet.document}>
                            <i className="ti ti-file-text me-1" aria-hidden="true" />Документ ОПиУ
                        </a> : remaining.length > 0 && <>
                            <ReferenceField
                                dictionary="employees"
                                value=""
                                disabled={busy}
                                placeholder="+ Добавить сотрудника"
                                buttonProps={{ 'aria-label': 'Добавить сотрудника' }}
                                items={remaining.map(({ id, name }) => ({ id, name }))}
                                onChange={(id) => {
                                    const person = remaining.find((p) => p.id === id);
                                    if (person) change([...lines, person]);
                                }}
                            />
                            {lines.length > 0 && fill}
                        </>}
                </div>
            </div>
            <div className="vf-ops-bar">
                <span className="vf-ops-bar__count">Ведомость · {month.split('-').reverse().join('.')}</span>
                <span className={'badge ' + (posted ? 'bg-green-lt' : 'bg-secondary-lt')}>{posted ? 'Начислено' : 'Черновик'}</span>
                {historical && <span>Версия {sheet.version} · Только просмотр</span>}
                <span>Сотрудники · {lines.length}</span>
                <span className="vf-ops-totals">
                    <span className="vf-ops-total">Фикс <Amount value={fixed} currency="₽" /></span>
                    <span className="vf-ops-total">Премии <Amount value={bonus} currency="₽" /></span>
                    <span className="vf-ops-total">Итого <Amount value={add(fixed, bonus)} currency="₽" /></span>
                </span>
            </div>
            {lines.length === 0 ? <EmptyState title={historical ? 'В этой версии нет начислений' : 'Ведомость пока пуста'}>
                {!locked && (remaining.length ? <>
                    <EmptyHint>Фикс и проекты загрузятся из карточек. Премии можно указать вручную.</EmptyHint>
                    {fill}
                </> : <>
                    <EmptyHint>Сначала добавьте сотрудников и укажите их фикс.</EmptyHint>
                    <a className="btn btn-primary" href={'/payroll?tab=employees&month=' + month}>Перейти к сотрудникам</a>
                </>)}
            </EmptyState> : <div className={'table-responsive ' + styles.tableArea}>
                <table className={table} aria-label="Начисления по сотрудникам">
                    <thead className="sticky-top"><tr><th>Сотрудник</th><th>Распределение</th><th className="text-end">Фикс, ₽</th>
                        <th className="text-end">Премия, ₽</th><th className="text-end">Итого, ₽</th>
                        {!locked && <th className="w-1"><span className="visually-hidden">Действия</span></th>}</tr></thead>
                    <tbody>{lines.map(line => {
                        const previous = saved.get(line.id);
                        const projectError = (field: 'shares' | 'bonuses', id: string) => {
                            const error = fields[line.id + '.' + field + '.' + id] ??
                                (groups.has(id) && previous?.[field][id] === undefined && 'Выберите конкретный проект. Для общих сумм есть проект „Общий“');
                            return error && <small className="d-block text-danger" role="alert">{error}</small>;
                        };
                        const allocation = <span>
                            {Object.entries(line.shares).map(([id, value]) => <span className="d-block" key={id}>{choices.projects[id] ?? 'Выберите проект'} · {value}%{projectError('shares', id)}</span>)}
                            {Object.entries(line.bonuses).map(([id, value]) => <span className="d-block vf-ops-sub" key={id}>
                                Премия · {choices.projects[id] ?? 'Проект недоступен'} · <Amount value={add('0', value)} currency="₽" />{projectError('bonuses', id)}
                            </span>)}
                        </span>;
                        return <tr key={line.id}>
                            <td><span className="vf-ops-strong">{line.name}</span>
                                <div className="vf-ops-sub">{choices.categories[line.category] ?? 'Статья недоступна'}
                                    {line.center && ' · ' + (choices.centers[line.center] ?? 'ЦФО недоступен')}</div></td>
                            <td>{locked ? allocation : <button className="btn btn-link text-start text-wrap p-0"
                                onClick={() => edit(line)}>
                                <span className="visually-hidden">Распределение · {line.name}</span>
                                {allocation}<i className="ti ti-pencil ms-2" aria-hidden="true" />
                            </button>}</td>
                            {(['fixed','bonus'] as const).map(key => <td data-label={key === 'fixed' ? 'Фикс, ₽' : 'Премия, ₽'} className={'text-end ' + styles.money} key={key}>
                                {locked ? <Amount value={add('0', line[key])} /> : <Decimal label={line.name + (key === 'fixed' ? ' фикс' : ' премия')}
                                    value={line[key]} onChange={value => update(line, {[key]:value})} />}
                            </td>)}
                            <td data-label="Итого, ₽" className="text-end fw-semibold"><Amount value={add(line.fixed,line.bonus)} /></td>
                            {!locked && <td><button className="btn btn-ghost-secondary vf-ops-icon" aria-label={'Убрать из ведомости ' + line.name}
                                title="Убрать из ведомости" onClick={() => change(lines.filter(row => row.id !== line.id))}>
                                <i className="ti ti-trash" aria-hidden="true" />
                            </button></td>}
                        </tr>;
                    })}</tbody>
                </table>
            </div>}
            {!historical && !posted && dirty && <div className="card-footer d-flex gap-2 flex-wrap align-items-center">
                <span className="text-secondary" role="status">{busy ? 'Сохранение…' : 'Есть несохранённые изменения'}</span>
                <button className="btn btn-primary ms-auto" disabled={busy} onClick={save}>Сохранить и проверить</button>
            </div>}
        </div>
        {!dirty && Object.keys(projects).length > 0 && <section id="payroll-projects" className="card cashflow-ops vf-ops mb-4">
            <div className="card-header py-3"><h2 className="card-title">{posted ? 'Расходы по проектам' : 'Предпросмотр ОПиУ'}</h2></div>
            <div className={'table-responsive ' + styles.tableArea}><table className={table} aria-label="Расходы по проектам">
                <thead><tr><th>Проект</th><th className="text-end">Фикс, ₽</th><th className="text-end">Премии, ₽</th><th className="text-end">Всего, ₽</th></tr></thead>
                <tbody>{Object.entries(projects).map(([id, row]) => <tr key={id}><td>{choices.projects[id] ?? 'Проект недоступен'}</td>
                    {[row.fixed,row.bonus,add(row.fixed,row.bonus)].map((value,index) =>
                        <td data-label={['Фикс, ₽','Премии, ₽','Всего, ₽'][index]} className={index === 2 ? 'text-end fw-semibold' : 'text-end'} key={index}><Amount value={value} /></td>)}</tr>)}</tbody>
            </table></div>
            {!historical && <div className="card-footer d-flex align-items-center gap-2 justify-content-between flex-wrap">
                <span>Итого за {month.split('-').reverse().join('.')} · <strong><Amount value={add(fixed, bonus)} currency="₽" /></strong></span>
                <button className={posted ? 'btn btn-outline-danger' : 'btn btn-primary'} disabled={busy} onClick={() => confirm(posted ? 'cancel' : 'post')}>
                    {posted ? 'Отменить начисление' : 'Начислить ЗП'}
                </button>
            </div>}
        </section>}
        {history.length > 0 && <details className="card vf-card p-3">
            <summary><i className="ti ti-history me-1" aria-hidden="true" />История изменений · {history.length}</summary>
            {history.map(row => <div key={row.version} className="d-flex align-items-center flex-wrap gap-2 border-top mt-3 pt-3">
                <a href={'/payroll?month=' + month + '&revision=' + row.version}>Версия {row.version}</a>
                <span className="text-secondary">{row.created_at} UTC</span>
                <span className={'badge ' + (row.document_id ? 'bg-green-lt' : 'bg-secondary-lt')}>{row.document_id ? 'Начислено' : 'Черновик'}</span>
                <span className="ms-auto"><Amount value={row.total} currency="₽" /></span>
            </div>)}
        </details>}
    </>;
}

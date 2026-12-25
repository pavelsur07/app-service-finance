import styles from './Payroll.module.css';
import { useState } from 'react';
import { SearchBox } from '@/react/shared/filters/SearchBox';
import { navClick } from '@/react/shared/lib/navClick';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import { Amount } from '@/react/shared/ui/Amount';
import { filterStaff, readStatus } from './staff';
import type { Status } from './staff';
import type { Employee, PayrollProps } from './payroll.types';

interface StaffProps extends Pick<PayrollProps, 'employees' | 'choices' | 'month'> {
    edit: (employee: Employee) => void;
    create: () => void;
}

const statuses = [['', 'Все'], ['active', 'Активные'], ['archived', 'В архиве']] as const;

export function StaffView({ employees, choices, month, edit, create }: StaffProps): JSX.Element {
    // Поисковый запрос может содержать ФИО. Оставляем его только в памяти вкладки.
    const [query, search] = useState('');
    const { state, navigate, hrefFor } = useUrlState(readStatus, (status: Status) =>
        '?tab=employees&month=' + month + (status ? '&status=' + status : ''));
    const visible = filterStaff(employees, query, state);
    const reset = (): void => { search(''); navigate(''); };

    if (!employees.length) return <div className="vf-ops-empty">
        <div className="vf-ops-empty__title">Пока нет сотрудников</div>
        <div className="vf-ops-empty__hint">Укажите фикс и доли проектов. Они попадут в ведомость при заполнении.</div>
        <button className="btn btn-primary" onClick={create}>Добавить сотрудника</button>
    </div>;

    return <>
        <div className="vf-ops-filterbar d-print-none">
            <div className="vf-ops-filterbar__row">
                <SearchBox key={query} value={query} placeholder="Имя или должность" ariaLabel="Имя или должность" onSubmit={search} />
                <div className="vf-ops-seg" role="group" aria-label="Статус сотрудника">
                    {statuses.map(([id, label]) => <a key={id} href={hrefFor(id)} className={state === id ? 'active' : undefined}
                        aria-current={state === id || undefined} onClick={navClick(() => navigate(id))}>{label}</a>)}
                </div>
                {(state || query) && <button className="btn btn-link" onClick={reset}>Сбросить фильтры</button>}
            </div>
        </div>
        <div className="vf-ops-bar" role="status">Сотрудники · {visible.length} из {employees.length}</div>
        {!visible.length ? <div className="vf-ops-empty">
            <div className="vf-ops-empty__title">Сотрудники не найдены</div>
            <div className="vf-ops-empty__hint">Измените запрос или выберите другой статус.</div>
        </div> : <div className={'table-responsive ' + styles.tableArea}>
            <table aria-label="Сотрудники" className={'table card-table table-vcenter vf-ops-table ' + styles.rows}>
                <thead className="sticky-top"><tr><th>Сотрудник</th><th>Статья ОПиУ</th><th>Проекты</th>
                    <th className="text-end">Фикс, ₽</th><th>Статус</th><th className="w-1"><span className="visually-hidden">Действия</span></th></tr></thead>
                <tbody>{visible.map(person => <tr key={person.id}>
                    <td>
                        <button className="btn btn-link p-0 text-start" onClick={() => edit(person)}>
                            <span className="vf-ops-clip" title={person.name}>{person.name}</span>
                        </button>
                        <span className="vf-ops-sub vf-ops-clip" title={person.position}>{person.position}</span>
                    </td>
                    <td data-label="Статья ОПиУ"><div>
                        <span className="vf-ops-clip" title={choices.categories[person.category]}>{choices.categories[person.category] ?? 'Выберите статью'}</span>
                        {person.center && <span className="vf-ops-sub vf-ops-clip" title={choices.centers[person.center]}>{choices.centers[person.center] ?? 'ЦФО недоступен'}</span>}
                    </div></td>
                    <td data-label="Проекты"><div>{Object.entries(person.shares).map(([id, value]) => <div key={id} className="d-flex gap-2">
                        <span className="vf-ops-clip" title={choices.projects[id]}>{choices.projects[id] ?? 'Проект недоступен'}</span>
                        <span className="text-secondary">{value}%</span>
                    </div>)}</div></td>
                    <td data-label="Фикс, ₽" className="text-end fw-semibold"><Amount value={person.fixed} /></td>
                    <td data-label="Статус"><span className={person.archived ? 'badge bg-secondary-lt' : 'badge bg-green-lt'}>
                        {person.archived ? 'В архиве' : 'Активен'}
                    </span></td>
                    <td><button className="btn btn-icon btn-ghost-secondary" aria-label={'Изменить карточку ' + person.name} onClick={() => edit(person)}>
                        <i className="ti ti-pencil" aria-hidden="true" />
                    </button></td>
                </tr>)}</tbody>
            </table>
        </div>}
    </>;
}

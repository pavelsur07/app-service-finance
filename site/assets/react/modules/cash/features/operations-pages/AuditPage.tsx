import { useEffect, useState } from 'react';
import { ReferenceField } from '@/react/shared/reference-picker';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { money } from '../operation/money';
import { ROUTES } from '../transactions-list/transactions.api';
import { auditChanges } from './auditChanges';
import { dateTimeRu } from './format';
import { API_URLS } from './operationsPages.api';
import type { AuditItem, AuditList } from './operationsPages.api';
import { PagedTable } from './PagedTable';
import { PageShell } from './PageShell';
import { usePagedList } from './usePagedList';

const ACTIONS: Readonly<Record<AuditItem['action'], string>> = {
    CREATE: 'Создана',
    UPDATE: 'Изменена',
    SOFT_DELETE: 'Удалена',
    DELETE: 'Удалена навсегда',
    RESTORE: 'Восстановлена',
};

function AuditRow({ item }: { item: AuditItem }): JSX.Element {
    const operation = item.operation;
    const changes = auditChanges(item.diff).map(change => (
        <div key={change.label}><span className="vf-ops-strong">{change.label}:</span> {change.text}</div>
    ));
    return (
        <tr>
            <td className="text-nowrap vf-ops-date">{dateTimeRu(item.created_at, true)}</td>
            <td className="text-nowrap">{ACTIONS[item.action]}</td>
            <td className="text-break">{item.actor ?? 'Система'}</td>
            <td className="text-break">
                {operation ? <a href={ROUTES.show(item.transaction_id)}>
                    {formatDateRu(operation.date)} · {operation.label ?? 'Без назначения'} · {operation.amount.startsWith('-') ? '' : '+'}{money(operation.amount, operation.currency)}
                </a> : <span className="vf-cx-s">Удалена навсегда</span>}
            </td>
            <td className="text-break">
                {changes.slice(0, 2)}
                {item.diff === null ? '—' : (
                    <details>
                        <summary className="vf-ops-sub">Подробности</summary>
                        {changes.slice(2)}
                        <pre className="text-wrap text-break mb-0 mt-1">{JSON.stringify(item.diff, null, 2)}</pre>
                    </details>
                )}
            </td>
        </tr>
    );
}

/** Вкладка «История»: журнал изменений операций ДДС. */
export function AuditPage(): JSX.Element {
    const list = usePagedList<AuditList>(API_URLS.audit);
    const { filters, apply } = list;
    const [actor, setActor] = useState(filters.actor ?? '');
    const [action, setAction] = useState(filters.action ?? '');
    useEffect(() => {
        setActor(filters.actor ?? '');
        setAction(filters.action ?? '');
    }, [filters]);
    const actors = list.resource.data?.actors ?? [];

    return (
        <PageShell tab="audit" title="История" lead="Журнал изменений операций: что изменилось, когда и кем.">
            <form key={JSON.stringify(filters)} className="vf-cx-pad vf-reference-grid" onSubmit={(event) => {
                event.preventDefault();
                const data = new FormData(event.currentTarget);
                apply({ transaction: filters.transaction, from: String(data.get('from')), to: String(data.get('to')), actor, action, q: String(data.get('q')).trim() });
            }}>
                <label>С даты<input name="from" type="date" defaultValue={filters.from} className="form-control" /></label>
                <label>По дату включительно<input name="to" type="date" defaultValue={filters.to} className="form-control" /></label>
                <ReferenceField buttonProps={{ 'aria-label': 'Действие' }} value={action} onChange={setAction} placeholder="Все действия" allLabel="Все действия"
                    items={Object.entries(ACTIONS).map(([id,label]) => ({ id, label }))} />
                <ReferenceField buttonProps={{ 'aria-label': 'Автор' }} value={actor} onChange={setActor} placeholder="Все авторы" allLabel="Все авторы"
                    items={[{ id: 'system', label: 'Система' }, ...actors.map(a => ({ id: a.id, label: a.email }))]} />
                <input name="q" defaultValue={filters.q} type="search" className="form-control" maxLength={200} aria-label="Поиск по истории" placeholder="Контрагент, назначение или сумма" />
                <div className="btn-list">
                    <button className="btn btn-primary" type="submit">Применить</button>
                    <a className="btn" href={ROUTES.audit}>Сбросить</a>
                </div>
                {filters.transaction && <span>История одной операции</span>}
            </form>
            <PagedTable
                list={list}
                resetHref={ROUTES.audit}
                loadingLabel="Загружаю историю"
                empty={Object.entries(filters).some(([key, value]) => key !== 'page' && value) ? 'По этому отбору ничего не нашлось' : 'Нет записей'}
                head={() => <tr><th>Дата и время</th><th>Действие</th><th>Пользователь</th><th>Операция</th><th>Изменения</th></tr>}
                rows={(data) => data.items.map((item) => <AuditRow key={item.id} item={item} />)}
            />
        </PageShell>
    );
}

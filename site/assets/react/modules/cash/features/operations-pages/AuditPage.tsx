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
    return (
        <tr>
            <td className="text-nowrap vf-ops-date">{dateTimeRu(item.created_at, true)}</td>
            <td className="text-nowrap">{ACTIONS[item.action]}</td>
            <td>{item.actor ?? 'Система'}</td>
            <td className="text-nowrap"><a href={ROUTES.show(item.transaction_id)} title={item.transaction_id}>Открыть операцию</a></td>
            <td className="text-break">
                {auditChanges(item.diff).map((change) => (
                    <div key={change.label}><span className="vf-ops-strong">{change.label}:</span> {change.text}</div>
                ))}
                {item.diff === null ? '—' : (
                    <details>
                        <summary className="vf-ops-sub">Подробности</summary>
                        <pre className="mb-0 mt-1">{JSON.stringify(item.diff, null, 2)}</pre>
                    </details>
                )}
            </td>
        </tr>
    );
}

/** Вкладка «История»: журнал изменений операций ДДС. */
export function AuditPage(): JSX.Element {
    const list = usePagedList<AuditList>(API_URLS.audit);

    return (
        <PageShell tab="audit" title="История" lead="Кто и когда создавал, менял, удалял и восстанавливал операции.">
            <PagedTable
                list={list}
                loadingLabel="Загружаю историю"
                empty="Нет записей"
                head={() => <tr><th>Дата и время</th><th>Действие</th><th>Пользователь</th><th>Операция</th><th>Изменения</th></tr>}
                rows={(data) => data.items.map((item) => <AuditRow key={item.id} item={item} />)}
            />
        </PageShell>
    );
}

import type { Organization, Pending } from './connection.types';

export interface OrganizationsCardProps {
    items: readonly Organization[];
    canWrite: boolean;
    busy: boolean;
    pending: Pending | null;
    onExport: (organization: Organization, allowed: boolean) => void;
}

export function OrganizationsCard({ items, canWrite, busy, pending, onExport }: OrganizationsCardProps): JSX.Element {
    const allowed = (item: Organization): boolean => (pending?.kind === 'export' && pending.id === item.id ? pending.allowed : item.export_allowed);

    return (
        <section className="card vf-ops mb-3" aria-labelledby="onec-organizations">
            <div className="card-header"><h2 className="card-title" id="onec-organizations">Организации</h2></div>
            {items.length === 0 ? (
                <div className="card-body text-secondary">Обработка ещё не прислала справочник организаций.</div>
            ) : (
                <div className="table-responsive">
                    <table className="table card-table table-vcenter vf-ops-table">
                        <thead>
                            <tr>
                                <th>Наименование</th>
                                <th>ИНН / КПП</th>
                                <th>Привязка</th>
                                <th>Загружать</th>
                            </tr>
                        </thead>
                        <tbody>
                            {items.map((item) => (
                                <tr key={item.id}>
                                    <td>
                                        <span className="vf-ops-strong">{item.name}</span>
                                        {!item.present && <>{' '}<span className="badge bg-secondary-lt">Нет в 1С</span></>}
                                    </td>
                                    <td className="text-nowrap">{item.inn ?? '—'} / {item.kpp ?? '—'}</td>
                                    <td className="text-secondary">{item.linked ? 'Привязана' : 'Не привязана'}</td>
                                    <td>
                                        {canWrite ? (
                                            <label className="form-check form-switch mb-0">
                                                <input
                                                    className="form-check-input"
                                                    type="checkbox"
                                                    role="switch"
                                                    aria-label={`Загружать документы ${item.name}`}
                                                    checked={allowed(item)}
                                                    // Не disabled: иначе на время запроса теряется фокус.
                                                    aria-disabled={busy}
                                                    onChange={(event) => !busy && onExport(item, event.target.checked)}
                                                />
                                            </label>
                                        ) : (
                                            <span className="text-secondary">{item.export_allowed ? 'Да' : 'Нет'}</span>
                                        )}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </section>
    );
}

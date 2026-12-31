import { formatDateRu } from '@/react/shared/period/periodPresets';
import { ROUTES } from './connection.api';
import type { Organization, Package } from './connection.types';
import { dateTimeRu, packageOutcome } from './format';

export function PackagesCard({ items, organizations }: { items: readonly Package[]; organizations: readonly Organization[] }): JSX.Element {
    return (
        <section className="card vf-ops mb-3" aria-labelledby="onec-packages">
            <div className="card-header"><h2 className="card-title" id="onec-packages">Пакеты</h2></div>
            {items.length === 0 ? (
                <div className="card-body text-secondary">Пакетов пока не было.</div>
            ) : (
                <div className="list-group list-group-flush">
                    {items.map((item) => <PackageRow key={item.package_id} item={item} organizations={organizations} />)}
                </div>
            )}
        </section>
    );
}

function PackageRow({ item, organizations }: { item: Package; organizations: readonly Organization[] }): JSX.Element {
    const { text, failed, errors } = packageOutcome(item);

    return (
        <div className="list-group-item" id={`package-${item.package_id}`}>
            <div>
                <strong>{item.kind === 'invoices' ? 'Счета на оплату' : 'Выписки'}</strong>, {formatDateRu(item.period_from)}–{formatDateRu(item.period_to)}, частей{' '}
                {item.parts_received} из {item.parts_total}{' '}
                <span className="text-secondary small text-break">{item.package_id}</span>
            </div>
            <div className={failed ? 'text-danger' : undefined}>
                {text}
                {errors !== null && <>{' '}<span className={errors > 0 ? 'text-danger' : 'text-secondary'}>Ошибок {errors}</span></>}
            </div>
            {item.last_issue && <div className="text-danger">Код ошибки · {item.last_issue}</div>}
            {item.scopes?.map((row) => (
                <div key={row.organization} className="small">
                    {organizations.find((org) => org.id === row.organization)?.name ?? row.organization} · {row.success ? 'Успешно' : 'Проверьте результат'} ·{' '}
                    загружено {row.applied + row.created}, обновлено {row.updated}, устарело {row.stale}, ошибок {row.errors + row.unlinked + row.missing}
                </div>
            ))}
            <ul className="list-inline mb-0">
                {item.parts.map((part) => (
                    <li key={part.id} className="list-inline-item">
                        <a href={ROUTES.rawPart(part.id)}>часть {part.part}</a>{' '}
                        <span className="text-secondary small">{dateTimeRu(part.received_at)}, документов {part.document_count}</span>
                    </li>
                ))}
            </ul>
            {item.warnings.length > 0 && (
                <ul className="text-warning small mb-0">
                    {item.warnings.map((warning) => <li key={warning}>{warning}</li>)}
                </ul>
            )}
        </div>
    );
}

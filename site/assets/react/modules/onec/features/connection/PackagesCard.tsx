import { formatDateRu } from '@/react/shared/period/periodPresets';
import { ROUTES } from './connection.api';
import type { Package } from './connection.types';
import { dateTimeRu, errorsText, packageOutcome } from './format';

export function PackagesCard({ items }: { items: readonly Package[] }): JSX.Element {
    return (
        <section className="card vf-ops mb-3" aria-labelledby="onec-packages">
            <div className="card-header"><h2 className="card-title" id="onec-packages">Пакеты</h2></div>
            {items.length === 0 ? (
                <div className="card-body text-secondary">Пакетов пока не было.</div>
            ) : (
                <div className="list-group list-group-flush">
                    {items.map((item) => <PackageRow key={item.package_id} item={item} />)}
                </div>
            )}
        </section>
    );
}

function PackageRow({ item }: { item: Package }): JSX.Element {
    const { text, failed, errors } = packageOutcome(item);

    return (
        <div className="list-group-item">
            <div>
                <strong>{item.kind === 'invoices' ? 'Счета на оплату' : 'Выписки'}</strong>, {formatDateRu(item.period_from)}–{formatDateRu(item.period_to)}, частей{' '}
                {item.parts_received} из {item.parts_total}{' '}
                <span className="text-secondary small text-break">{item.package_id}</span>
            </div>
            <div className={failed ? 'text-danger' : undefined}>
                {text}
                {errors !== null && <>{' '}<span className={errors > 0 ? 'text-danger' : 'text-secondary'}>{errorsText(errors, item.result?.closed_period ?? 0)}</span></>}
            </div>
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

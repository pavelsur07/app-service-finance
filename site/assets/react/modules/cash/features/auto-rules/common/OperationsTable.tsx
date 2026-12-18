import { currencySymbol } from '@/react/shared/format/amount';
import { Amount } from '@/react/shared/ui/Amount';
import { Pagination } from '@/react/shared/ui/Pagination';
import type { OperationsPage } from './autoRules.api';
import { formatDateRu } from './format';
import { ROUTES } from './routes';

/** Шапка таблицы — и для скелета первой загрузки. */
export const OPERATIONS_COLUMNS = ['Дата операции', 'Назначение платежа', 'Сумма'] as const;

export interface OperationsTableProps {
    operations: OperationsPage;
    pageHref: (page: number) => string;
    onPage: (page: number) => void;
}

/** Операции показателя (`_quality_operations.html.twig`): дата-ссылка, назначение, сумма, пагинация по 50. */
export function OperationsTable({ operations, pageHref, onPage }: OperationsTableProps): JSX.Element {
    return (
        <div className="card table-responsive">
            <table className="table">
                <thead>
                    <tr><th>Дата операции</th><th>Назначение платежа</th><th className="text-end">Сумма</th></tr>
                </thead>
                <tbody>
                    {operations.items.map((operation) => (
                        <tr key={operation.id}>
                            <td><a href={ROUTES.transaction(operation.id)}>{formatDateRu(operation.occurred_at)}</a></td>
                            <td>{operation.description || '—'}</td>
                            <td className="text-end text-nowrap"><Amount value={operation.amount} currency={currencySymbol(operation.currency)} /></td>
                        </tr>
                    ))}
                    {operations.items.length === 0 && <tr><td colSpan={3}>За этот период операций нет.</td></tr>}
                </tbody>
            </table>
            <div className="card-footer">
                <Pagination page={operations.page} perPage={operations.limit} total={operations.total} hrefFor={pageHref} onPage={onPage} />
            </div>
        </div>
    );
}

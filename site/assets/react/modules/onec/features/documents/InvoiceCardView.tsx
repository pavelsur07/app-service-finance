import { EmptyState } from '@/react/shared/ui/EmptyState';
import { formatDecimal } from '@/react/shared/format/amount';
import { navClick } from '@/react/shared/lib/navClick';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import type { InvoiceCard } from './documents.types';
import { LoadState, Money, StatusBadges } from './parts';
import { precision } from './precision';

export interface InvoiceCardViewProps {
    data: InvoiceCard | null;
    loading: boolean;
    error: string | null;
    onRetry: (() => void) | null;
    backHref: string;
    onBack: () => void;
}

/** Счёт из 1С с исходными позициями. */
export function InvoiceCardView({ data, loading, error, onRetry, backHref, onBack }: InvoiceCardViewProps): JSX.Element {
    const invoice = data?.invoice;

    return (
        <>
            <div className="card-body">
                <a href={backHref} onClick={navClick(onBack)}>← К списку счетов</a>
                {invoice !== undefined && (
                    <>
                        <h2 className="mt-3 mb-1">Счёт {invoice.number ?? 'без номера'} от {formatDateRu(invoice.date)}</h2>
                        <div className="d-flex flex-wrap align-items-center gap-2">
                            <span>{invoice.counterparty ?? 'Покупатель не указан'}</span>
                            <span><StatusBadges status={invoice.status} posted={invoice.posted} /></span>
                            {invoice.due_date !== null && <span className="text-secondary">Оплатить до {formatDateRu(invoice.due_date)}</span>}
                        </div>
                    </>
                )}
            </div>
            <LoadState loading={loading} empty={data === null} error={error} onRetry={onRetry} />
            {data !== null && invoice !== undefined && (
                <>
                    <div className="vf-ops-bar">
                        <span className="vf-ops-total">Итого <Money value={invoice.amount} currency={invoice.currency} />{invoice.currency === null && ' без валюты'}</span>
                        <span className="vf-ops-total">НДС <Money value={data.vat_amount} currency={invoice.currency} /></span>
                        <span className="vf-ops-total">Оплачено <Money value={invoice.paid_amount} currency={invoice.currency} /></span>
                    </div>
                    {data.items.length === 0 ? (
                        <EmptyState title="В документе нет позиций" />
                    ) : (
                        <div className="table-responsive">
                            <table className="table card-table table-vcenter vf-ops-table">
                                <thead>
                                    <tr>
                                        <th className="w-1">№</th>
                                        <th>Наименование и содержание</th>
                                        <th>Ед.</th>
                                        <th className="text-end">Количество</th>
                                        <th className="text-end">Цена</th>
                                        <th className="text-end">Сумма</th>
                                        <th className="text-end text-nowrap">Ставка НДС</th>
                                        <th className="text-end">НДС</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {data.items.map((item, index) => (
                                        // Номер строки в 1С может повториться.
                                        <tr key={index}>
                                            <td>{item.line_no}</td>
                                            <td>
                                                {item.name !== null && <div className="vf-ops-strong">{item.name}</div>}
                                                {item.content !== null && <div className="vf-ops-sub">{item.content}</div>}
                                            </td>
                                            <td>{item.unit ?? '—'}</td>
                                            <td className="text-end text-nowrap">{item.quantity === null ? '—' : formatDecimal(item.quantity, precision(item.quantity, 0))}</td>
                                            <td className="text-end text-nowrap"><Money value={item.price} /></td>
                                            <td className="text-end text-nowrap"><Money value={item.amount} /></td>
                                            <td className="text-end text-nowrap">{item.vat_rate ?? '—'}</td>
                                            <td className="text-end text-nowrap"><Money value={item.vat_amount} /></td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </>
            )}
        </>
    );
}

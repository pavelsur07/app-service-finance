import type { ReactNode } from 'react';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { Amount } from '@/react/shared/ui/Amount';
import { money } from './money';
import type { Card } from './operation.api';

export interface OperationDocumentsProps {
    card: Card;
    documentHref: (id: string) => string;
    /** Кнопка создания документа. */
    action?: ReactNode;
}

/** «Не разнесено», «Разнесено полностью», «Превышение» — остаток операции относительно документов ОПиУ. */
function restText({ pnl, currency }: Card): string {
    switch (pnl.state) {
        case 'none':
            return 'Не разнесено в ОПиУ';
        case 'full':
            return 'Разнесено полностью';
        case 'partial':
            return `Не разнесено ${money(pnl.unallocated, currency)}`;
        case 'over':
            return `Превышение на ${money(pnl.unallocated.replace('-', ''), currency)}`;
    }
}

/** Документы ОПиУ операции: суммы в её валюте и со знаком её направления. */
export function OperationDocuments({ card, documentHref, action }: OperationDocumentsProps): JSX.Element {
    const inflow = card.direction === 'INFLOW';

    return (
        <section className="dds-card" aria-labelledby="dds-op-docs-title">
            <div className="dds-card__head">
                <h2 className="dds-card__title" id="dds-op-docs-title">Документы ОПиУ на основании операции</h2>
                {action}
            </div>
            {card.documents.length === 0 ? (
                <p className="dds-card__empty">К операции не привязано ни одного документа ОПиУ.</p>
            ) : (
                <div className="table-responsive">
                    <table className="table card-table align-middle dds-docs">
                        <thead>
                            <tr>
                                <th className="text-nowrap">Документ</th>
                                <th className="dds-docs__desc">Описание</th>
                                <th className="text-end text-nowrap">{card.currency === 'RUB' ? 'Сумма, ₽' : `Сумма, ${card.currency}`}</th>
                                <th className="text-end"><span className="visually-hidden">Действия</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            {card.documents.map((document) => (
                                <tr key={document.id}>
                                    <td className="text-nowrap">
                                        <div>{document.number ?? '—'}</div>
                                        <div className="dds-docs__muted">{formatDateRu(document.date)}</div>
                                    </td>
                                    <td className="dds-docs__desc">
                                        <div>{document.description ?? '—'}</div>
                                        {document.counterparty !== null && <div className="dds-docs__muted">{document.counterparty}</div>}
                                    </td>
                                    <td className="text-end"><Amount value={document.amount} income={inflow} signed negate={!inflow} /></td>
                                    <td className="text-end"><a href={documentHref(document.id)} className="dds-docs__open">Открыть</a></td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            <div className="dds-docs__total">
                <span><span className="dds-docs__muted">Разнесено в ОПиУ</span> <strong>{money(card.pnl.allocated, card.currency)}</strong></span>
                <span className={`dds-badge dds-badge--rest-${card.pnl.state}`}>{restText(card)}</span>
            </div>
        </section>
    );
}

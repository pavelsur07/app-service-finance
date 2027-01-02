import { formatDecimal } from '@/react/shared/format/amount';
import { useResource } from '@/react/shared/lib/useResource';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { BlockSkeleton, LoadState } from '@/react/shared/ui/LoadState';
import { plainMoney } from './amounts';
import { basisLink } from './Basis';
import { API_URLS, ROUTES } from './document.api';
import type { BalancePosting, Card } from './document.api';
import { cardCrumb, cardTitle, DocumentHead } from './DocumentHead';
import type { SavedDocumentPageProps } from './EditorPages';
import { FxRate } from './FxRate';

const NATURES = {
    INCOME: { label: 'Доход', badge: 'bg-green-lt text-green' },
    EXPENSE: { label: 'Расход', badge: 'bg-red-lt text-red' },
    MIXED: { label: 'Доходы и расходы', badge: 'bg-purple-lt text-purple' },
    UNKNOWN: { label: 'Неизвестно', badge: 'bg-secondary-lt' },
} as const;

/** Просмотр документа ОПиУ. */
export function ShowPage({ id }: SavedDocumentPageProps): JSX.Element {
    const card = useResource<Card>(API_URLS.card(id));

    return (
        <LoadState resource={card} resetHref={ROUTES.show(id)} notFound={{ href: ROUTES.list, label: 'К списку документов' }} skeleton={<BlockSkeleton label="Загружаю документ" lines={8} />}>
            {(document) => <DocumentCard card={document} />}
        </LoadState>
    );
}

export function DocumentCard({ card }: { card: Card }): JSX.Element {
    const { links } = card;

    return (
        <>
            <DocumentHead
                title={cardTitle(card)}
                crumb={cardCrumb(card)}
                card={card}
                actions={
                    <>
                        {links.settlementSource !== null && <a className="btn" href={links.settlementSource}>Основание взаиморасчётов</a>}
                        {links.settlementCard !== null && <a className="btn" href={links.settlementCard}>Взаиморасчёты контрагента</a>}
                        <a className="btn" href={ROUTES.json(card.id)} target="_blank" rel="noopener"><i className="ti ti-download me-1" aria-hidden="true" /> Выгрузить JSON</a>
                        {links.payroll !== null && <a className="btn btn-primary" href={links.payroll}>Ведомость ЗП</a>}
                        {card.actions.edit && <a className="btn btn-primary" href={ROUTES.edit(card.id)}><i className="ti ti-pencil me-1" aria-hidden="true" /> Редактировать</a>}
                    </>
                }
            />
            <section className="card vf-card vf-docform-section mb-4" aria-labelledby="doc-show-main">
                <div className="card-header"><h2 className="card-title" id="doc-show-main">Основные данные</h2></div>
                <div className="card-body">
                    <dl className="vf-docform-facts">
                        <div><dt>Дата</dt><dd>{formatDateRu(card.date)}</dd></div>
                        <div><dt>Номер</dt><dd>{card.number || '—'}</dd></div>
                        <div><dt>Тип</dt><dd>{card.typeLabel}</dd></div>
                        <div><dt>Природа</dt><dd><span className={`badge ${NATURES[card.nature].badge}`}>{NATURES[card.nature].label}</span></dd></div>
                        <div><dt>Контрагент</dt><dd>{card.counterparty?.name ?? '—'}</dd></div>
                        <div><dt>Проект</dt><dd>{card.project?.name ?? '—'}</dd></div>
                        {card.basis !== null && <div><dt>Основание</dt><dd>{basisLink(card.basis)}</dd></div>}
                        <FxRate card={card} />
                        <BalanceFact id={card.id} />
                    </dl>
                    {card.description && <p className="vf-docform-note">{card.description}</p>}
                </div>
            </section>
            <OperationsTable card={card} />
        </>
    );
}

/** Начисление в Балансе; без доступа к нему или без начисления строки нет. */
function BalanceFact({ id }: { id: string }): JSX.Element | null {
    const { data } = useResource<BalancePosting>(API_URLS.balance(id));
    if (data === null || (data.document === null && !data.waiting && data.failure === null)) {
        return null;
    }

    return (
        <div>
            <dt>Баланс</dt>
            <dd>
                {data.document !== null && <a href={ROUTES.balanceDocument(data.document.id)}>Документ № {data.document.number}</a>}
                {data.failure !== null ? <div>{data.failure}</div> : data.waiting && <div>Ожидает проведения</div>}
            </dd>
        </div>
    );
}

function OperationsTable({ card }: { card: Card }): JSX.Element {
    const foreign = card.fx !== null;

    return (
        <section className="card vf-card vf-docform-section mb-4" aria-labelledby="doc-show-ops">
            <div className="card-header"><h2 className="card-title" id="doc-show-ops">Операции документа <span className="cnt">{card.operations.length}</span></h2></div>
            <div className="table-responsive">
                <table className="table card-table vf-table">
                    <thead>
                        <tr>
                            <th>Статья ОПиУ</th>
                            <th>Тип</th>
                            <th className="text-end">Сумма{card.currency === 'RUB' && ', ₽'}</th>
                            {foreign && <th className="text-end text-nowrap">В ОПиУ, ₽</th>}
                            <th>Контрагент</th>
                            <th>Комментарий</th>
                        </tr>
                    </thead>
                    <tbody>
                        {card.operations.map((operation) => (
                            <tr key={operation.id}>
                                <td>{operation.category?.name ?? <span className="vf-ops-badge-warn">Без статьи</span>}</td>
                                <td><OperationNature operation={operation} /></td>
                                <td className="text-end text-nowrap">{plainMoney(operation.amount, card.currency)}</td>
                                {foreign && <td className="text-end text-nowrap">{operation.amountRub === null ? '—' : formatDecimal(operation.amountRub, 2)}</td>}
                                <td>{operation.counterparty ?? '—'}</td>
                                <td>{operation.comment || '—'}</td>
                            </tr>
                        ))}
                        {card.operations.length === 0 && <tr><td colSpan={foreign ? 6 : 5} className="text-center text-secondary">Операций нет</td></tr>}
                    </tbody>
                </table>
            </div>
        </section>
    );
}

function OperationNature({ operation }: { operation: Card['operations'][number] }): JSX.Element {
    if (operation.nature === null) {
        return operation.category === null ? <span className="vf-ops-badge-warn">Нужно указать статью</span> : <>—</>;
    }

    return (
        <>
            <span className={`badge ${NATURES[operation.nature].badge}`}>{NATURES[operation.nature].label}</span>
            {operation.refund && <span className="vf-sub ms-1">возврат, вычитается</span>}
            {operation.category === null && <span className="vf-sub ms-1">нужно указать статью</span>}
        </>
    );
}

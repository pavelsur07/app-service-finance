import { useMemo, useState } from 'react';
import { leaveNotice, useNextNotice } from '@/react/shared/lib/nextNotice';
import { useResource } from '@/react/shared/lib/useResource';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { errorText, NoticeBar } from '@/react/shared/ui/Notice';
import type { Notice } from '@/react/shared/ui/Notice';
import { BlockSkeleton, LoadState } from '../auto-rules/common/LoadState';
import { cashApi, ROUTES } from '../transactions-list/transactions.api';
import { DeletedBanner, DeleteDialog } from './CardParts';
import { CreateDocumentButton } from './CreateDocumentButton';
import { money } from './money';
import { API_URLS, LINKS, operationApi } from './operation.api';
import type { Card } from './operation.api';
import { OperationDocuments } from './OperationDocuments';
import { RefundsSection } from './RefundsSection';
import type { OperationPageProps } from './types';
import { useCreateDocument } from './useCreateDocument';

/** Просмотр операции: реквизиты, статьи, документы ОПиУ, возвраты. */
export function ShowPage({ id, csrfToken, canWrite }: OperationPageProps): JSX.Element {
    const card = useResource<Card>(API_URLS.card(id));

    return (
        <LoadState resource={card} resetHref={ROUTES.show(id)} notFound={{ href: ROUTES.index, label: 'К списку операций' }} skeleton={<BlockSkeleton label="Загружаю операцию" lines={8} />}>
            {(data) => <OperationCard card={data} csrfToken={csrfToken} canWrite={canWrite} onReload={card.reload} />}
        </LoadState>
    );
}

interface OperationCardProps {
    card: Card;
    csrfToken: string;
    canWrite: boolean;
    onReload: () => void;
}

function OperationCard({ card, csrfToken, canWrite, onReload }: OperationCardProps): JSX.Element {
    const api = useMemo(() => operationApi(csrfToken), [csrfToken]);
    const cash = useMemo(() => cashApi(csrfToken), [csrfToken]);
    const arrived = useNextNotice();
    const [notice, setNotice] = useState<Notice | null>(arrived === null ? null : { variant: 'success', text: arrived });
    const [deleting, setDeleting] = useState(false);
    const showError = (error: unknown): void => setNotice({ variant: 'danger', text: errorText(error) });
    const pnlDocument = useCreateDocument(cash, card.id, card.occurred_at);
    const { actions } = card;

    return (
        <div className="dds-op">
            <div className="dds-op__head">
                <div className="dds-op__heading">
                    <h1 className="dds-op__title">Операция ДДС от {formatDateRu(card.occurred_at)}</h1>
                    <span className="badge">{card.direction === 'INFLOW' ? 'Приток' : 'Отток'}</span>
                    {card.source.from_bank && <span className="dds-badge dds-badge--bank">Из выписки</span>}
                    {card.deleted_at !== null && <span className="dds-badge dds-badge--deleted">Удалена</span>}
                </div>
                <div className="d-flex flex-wrap gap-2">
                    {actions.edit && <a href={ROUTES.splits(card.id)} className="btn dds-op__btn">{card.splits.length > 1 ? 'Изменить разбивку' : 'Разбить по статьям'}</a>}
                    {actions.delete && <button type="button" className="btn dds-op__btn text-danger" onClick={() => setDeleting(true)}>Удалить</button>}
                    {actions.edit && <a href={ROUTES.edit(card.id)} className="btn btn-primary dds-op__save">Редактировать</a>}
                </div>
            </div>

            <NoticeBar notice={notice} onClose={() => setNotice(null)} />
            <DeletedBanner card={card} onRestore={() => { cash.restore([card.id]).then(onReload, showError); }} />
            {card.transfer_id !== null && (
                <div className="alert alert-info d-block" role="status">
                    Это операция перевода. Изменение и удаление выполняются только для всего перевода.{' '}
                    <a href={ROUTES.transfer(card.transfer_id)} className="alert-link">Открыть перевод</a>
                </div>
            )}

            <div className="vf-cx-grid">
                <div className="dds-op__main">
                    <section className="card" aria-labelledby="dds-op-details-title">
                        <div className="vf-cx-hero">
                            <div className="text-break">
                                <h2 className="vf-cx-hero__sum" id="dds-op-details-title">
                                    {card.direction === 'INFLOW' ? '+' : '−'}{money(card.amount, card.currency)}
                                </h2>
                                <p>{card.counterparty?.name ?? card.description ?? 'Операция'}</p>
                            </div>
                        </div>
                        <Details card={card} />
                    </section>
                    {!card.is_transfer && <>
                    <OperationDocuments
                        card={card}
                        documentHref={LINKS.document}
                        action={<CreateDocumentButton action={actions.create_document} busy={pnlDocument.busy} onClick={pnlDocument.start} />}
                    />
                    {actions.create_document?.reason && !actions.create_document.allowed && <p className="vf-cx-s">{actions.create_document.reason}</p>}
                    {/* Для удалённой раздел скрыт: после восстановления возвраты читаются заново. */}
                    <RefundsSection key={card.deleted_at ?? ''} card={card} api={api} />
                    </>}
                </div>
                <aside className="dds-op__aside">
                    <section className="card" aria-labelledby="dds-op-links-title">
                        <div className="vf-cx-h"><h2 id="dds-op-links-title">Что ещё можно</h2></div>
                        <div className="card-body d-grid gap-2">
                            {card.counterparty === null
                                ? <span className="text-muted">Контрагент не указан.</span>
                                : <a href={LINKS.settlements(card.counterparty.id)}>Взаиморасчёты контрагента</a>}
                            {canWrite && actions.edit && <a href={LINKS.settlementSource(card.id)}>Учесть оплату во взаиморасчётах</a>}
                            {actions.edit && <a href={ROUTES.newRuleFrom(card.id)}>Создать правило</a>}
                            <a href={ROUTES.audit + '?transaction=' + encodeURIComponent(card.id)}>История</a>
                        </div>
                    </section>
                </aside>
            </div>

            <div className="dds-op__bar">
                <span className="dds-op__status" />
                <a href={ROUTES.index} className="btn dds-op__btn">К списку</a>
            </div>
            {pnlDocument.dialog}
            {deleting && (
                <DeleteDialog
                    card={card}
                    onConfirm={() => api.remove(card.id).then(() => {
                        leaveNotice('Операция удалена.');
                        window.location.assign(ROUTES.index);
                    })}
                    onClose={() => setDeleting(false)}
                />
            )}
        </div>
    );
}

function Details({ card }: { card: Card }): JSX.Element {
    const { counterparty, responsibility_center: center } = card;

    return (
        <dl className="vf-cx-dl">
            <div><dt>Дата</dt><dd>{formatDateRu(card.occurred_at)}</dd></div>
            <div><dt>Источник</dt><dd>{card.source.label}</dd></div>
            <div><dt>Счёт</dt><dd>{card.account.name}</dd></div>
            <div>
                <dt>Статья</dt>
                <dd>
                    {/* При нескольких статьях — все строки с суммами: иначе операция выглядит как без статьи. */}
                    {card.splits.length === 0 ? 'Не распределено' : card.splits.map((split, index) => (
                        <div key={index}>
                            {split.path.join(' / ')}
                            {card.splits.length > 1 && <span className="text-muted"> — {money(split.amount, card.currency)}</span>}
                        </div>
                    ))}
                </dd>
            </div>
            <div><dt>Проект</dt><dd>{card.project?.name ?? '—'}</dd></div>
            <div><dt>ЦФО</dt><dd>{center === null ? '—' : center.label + (center.is_archived ? ' (архив)' : '')}</dd></div>
            <div><dt>Контрагент</dt><dd>{counterparty === null ? '—' : counterparty.name + (counterparty.is_archived ? ' (архив)' : '')}</dd></div>
            <div><dt>Описание</dt><dd className="text-break">{card.description ?? '—'}</dd></div>
        </dl>
    );
}

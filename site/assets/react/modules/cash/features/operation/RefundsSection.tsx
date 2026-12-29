import { useState } from 'react';
import { useResource } from '@/react/shared/lib/useResource';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { errorText, NoticeBar } from '@/react/shared/ui/Notice';
import type { Notice } from '@/react/shared/ui/Notice';
import { BlockSkeleton, LoadState } from '../auto-rules/common/LoadState';
import { useScrollToHash } from '../auto-rules/common/useScrollToHash';
import { ROUTES } from '../transactions-list/transactions.api';
import { money } from './money';
import { API_URLS, LINKS } from './operation.api';
import type { Card, OperationApi, Refunds } from './operation.api';

export interface RefundsSectionProps {
    card: Card;
    api: OperationApi;
    /** Несохранённые правки: связь подбирается по сохранённым реквизитам, поэтому сначала сохранить. */
    locked?: boolean;
}

const DECISIONS = { reverse: 'Сторно подтверждено', exclude: 'Не влияет на ОПиУ', keep: 'Без сторно' } as const;

/** «Возвраты»: связи операции либо подбор исходной оплаты. */
export function RefundsSection({ card, api, locked = false }: RefundsSectionProps): JSX.Element | null {
    const [page, setPage] = useState(1);
    const refunds = useResource<Refunds>(API_URLS.refunds(card.id, page));
    const [notice, setNotice] = useState<Notice | null>(null);
    const [busy, setBusy] = useState(false);
    useScrollToHash(refunds.data !== null);

    const run = (request: Promise<void>, text: string): void => {
        setBusy(true);
        setNotice(null);
        request.then(
            () => setNotice({ variant: 'success', text }),
            (error: unknown) => setNotice({ variant: 'danger', text: errorText(error) }),
        ).finally(() => {
            setBusy(false);
            setPage(1);
            // И после отказа: реквизиты или связь могли измениться в другой вкладке.
            refunds.reload();
        });
    };

    if (refunds.data?.visible === false) {
        return card.is_transfer ? <p id="refunds" className="text-muted">Для перевода между счетами подбор возвратов недоступен.</p> : null;
    }

    return (
        <section id="refunds" className="dds-card" aria-labelledby="dds-op-refunds-title">
            <h2 className="dds-card__title" id="dds-op-refunds-title">Возвраты</h2>
            <div className="card-body">
                <NoticeBar notice={notice} onClose={() => setNotice(null)} />
                {locked ? (
                    <p className="mb-0" role="status">Сохраните изменения операции, чтобы продолжить работу с возвратами.</p>
                ) : (
                    <LoadState resource={refunds} resetHref={ROUTES.refunds(card.id)} notFound={{ href: ROUTES.index, label: 'К списку операций' }} skeleton={<BlockSkeleton label="Загружаю возвраты" />}>
                        {(data) => (
                            <>
                                {data.links.length > 0
                                    ? <Links currency={data.currency} links={data.links} canLink={data.can_link} busy={busy} onUnlink={(link) => run(api.unlinkRefund(link.refund_id, link.original_id), 'Связь с оплатой снята.')} />
                                    : <Candidates card={card} data={data} busy={busy} onPage={setPage} onLink={(item) => run(api.linkRefund(card.id, item.id, item.version), 'Возврат связан с оплатой. Документы ОПиУ не изменились.')} />}
                                <p className="text-muted mb-0">
                                    Связь не меняет статьи ДДС и документы ОПиУ. Решение по ОПиУ или активное сторно защищает связь от снятия.
                                    Без защиты изменение реквизитов или удаление операции снимает связь.
                                </p>
                            </>
                        )}
                    </LoadState>
                )}
            </div>
        </section>
    );
}

interface LinksProps {
    currency: string;
    links: Refunds['links'];
    canLink: boolean;
    busy: boolean;
    onUnlink: (link: Refunds['links'][number]) => void;
}

function Links({ currency, links, canLink, busy, onUnlink }: LinksProps): JSX.Element {
    const first = links[0];

    return (
        <>
            {first?.is_original === true && (
                <p className="fw-semibold">
                    {Number(first.remaining) === 0 ? 'Возвращено полностью' : `Частичный возврат. Осталось вернуть ${money(first.remaining, currency)}`}
                </p>
            )}
            {links.map((link) => (
                <div key={link.refund_id} className="d-flex flex-wrap gap-2 align-items-center justify-content-between mb-2">
                    <a href={ROUTES.refunds(link.is_original ? link.refund_id : link.original_id)}>
                        {link.is_original ? 'Возврат' : 'Исходная оплата'} от {formatDateRu(link.occurred_at)} · {money(link.amount, currency)}
                    </a>
                    <span className="text-muted">{link.decision === null ? 'Нужно решение по ОПиУ' : DECISIONS[link.decision]}</span>
                    {link.can_review && (
                        <a className="btn btn-sm btn-outline-primary" href={LINKS.refundPl(link.refund_id)}>
                            {link.decision !== null || !canLink ? 'Решение по ОПиУ' : 'Как учесть в ОПиУ'}
                        </a>
                    )}
                    {link.can_unlink && <button type="button" className="btn btn-sm btn-outline-secondary" disabled={busy} onClick={() => onUnlink(link)}>Снять связь</button>}
                </div>
            ))}
        </>
    );
}

interface CandidatesProps {
    card: Card;
    data: Refunds;
    busy: boolean;
    onPage: (page: number) => void;
    onLink: (item: Refunds['candidates'][number]) => void;
}

function Candidates({ card, data, busy, onPage, onLink }: CandidatesProps): JSX.Element {
    // Валюта и суммы — из одного ответа: карточка могла устареть.
    const { currency } = data;
    if (!data.can_link) {
        return <p>Связанных операций нет.</p>;
    }
    if (card.counterparty === null) {
        return <p>Для подбора исходной оплаты укажите контрагента.</p>;
    }

    return (
        <>
            {data.candidates.length === 0
                ? <p>Нет подходящих оплат в открытом периоде. Проверьте контрагента, валюту, дату и доступный остаток.</p>
                : <p>Если эта операция — возврат, выберите исходную оплату. Сверьте назначение и статью обеих операций.</p>}
            {data.candidates.map((item) => (
                <div key={item.id} className="border-top py-3 d-flex align-items-center flex-wrap gap-3 justify-content-between">
                    <div className="text-break">
                        <a className="fw-semibold" href={ROUTES.show(item.id)}>{formatDateRu(item.occurred_at)} · {money(item.amount, currency)} · {item.account}</a>
                        <div>{item.category ?? 'Без статьи'} · Доступно {money(item.available, currency)}</div>
                        <div className="text-muted">{item.description}</div>
                    </div>
                    <button type="button" className="btn btn-outline-primary" disabled={busy} onClick={() => onLink(item)}>Подтвердить возврат {money(data.amount, currency)}</button>
                </div>
            ))}
            {(data.page > 1 || data.has_more) && (
                <nav aria-label="Подбор оплаты" className="d-flex gap-3 mb-3">
                    {data.page > 1 && <button type="button" className="btn btn-link p-0" onClick={() => onPage(data.page - 1)}>Предыдущие оплаты</button>}
                    {data.has_more && <button type="button" className="btn btn-link p-0" onClick={() => onPage(data.page + 1)}>Следующие оплаты</button>}
                </nav>
            )}
        </>
    );
}

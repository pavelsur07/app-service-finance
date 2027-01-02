import { useMemo, useRef, useState } from 'react';
import { leaveNotice, useNextNotice } from '@/react/shared/lib/nextNotice';
import { useResource } from '@/react/shared/lib/useResource';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { ConfirmDialog } from '@/react/shared/ui/ConfirmDialog';
import { errorText, NoticeBar } from '@/react/shared/ui/Notice';
import type { Notice } from '@/react/shared/ui/Notice';
import { LoadState } from '../auto-rules/common/LoadState';
import { money } from '../operation/money';
import type { OperationPageProps } from '../operation/types';
import { dateTimeRu } from '../operations-pages/format';
import { ROUTES } from '../transactions-list/transactions.api';
import { LIST, skeleton } from './EditorPages';
import { API_URLS, editHref, transferApi } from './transfer.api';
import type { Card, Leg } from './transfer.api';
import { rateText } from './transferForm';

/** Просмотр перевода: обе стороны, курс, действия над парой операций. */
export function ShowPage({ id, csrfToken, canWrite }: OperationPageProps): JSX.Element {
    const card = useResource<Card>(API_URLS.card(id));

    return (
        <LoadState resource={card} resetHref={ROUTES.transfer(id)} notFound={LIST} skeleton={skeleton}>
            {(data) => <TransferCard card={data} csrfToken={csrfToken} canWrite={canWrite} onReload={card.reload} />}
        </LoadState>
    );
}

interface TransferCardProps {
    card: Card;
    csrfToken: string;
    canWrite: boolean;
    onReload: () => void;
}

function TransferCard({ card, csrfToken, canWrite, onReload }: TransferCardProps): JSX.Element {
    const api = useMemo(() => transferApi(csrfToken), [csrfToken]);
    const arrived = useNextNotice();
    const [notice, setNotice] = useState<Notice | null>(arrived === null ? null : { variant: 'success', text: arrived });
    const [deleting, setDeleting] = useState(false);
    const refused = useRef(false);
    const [restoring, setRestoring] = useState(false);
    const { actions } = card;
    const restore = (): void => {
        setRestoring(true);
        api.restore(card.id).then(
            () => setNotice({ variant: 'success', text: 'Перевод восстановлен вместе с обеими операциями.' }),
            (error: unknown) => setNotice({ variant: 'danger', text: errorText(error) }),
        ).finally(() => {
            setRestoring(false);
            // И после отказа: перевод могли восстановить в другой вкладке.
            onReload();
        });
    };

    return (
        <div className="dds-op">
            <div className="dds-op__head">
                <div className="dds-op__heading">
                    <h1 className="dds-op__title">Перевод от {formatDateRu(card.occurred_at)}</h1>
                    {card.deleted_at === null ? <span className="dds-badge dds-badge--in">Проведён</span> : <span className="dds-badge dds-badge--deleted">Удалён</span>}
                </div>
                <div className="d-flex flex-wrap gap-2">
                    {actions.delete && <button type="button" className="btn dds-op__btn text-danger" onClick={() => setDeleting(true)}>Удалить перевод</button>}
                    {actions.edit && <a href={editHref(card.id)} className="btn btn-primary dds-op__save">Редактировать</a>}
                </div>
            </div>
            <NoticeBar notice={notice} onClose={() => setNotice(null)} />
            {card.deleted_at !== null && (
                <div className="dds-op__banner dds-op__banner--warn" role="status">
                    <div><strong>Перевод удалён {dateTimeRu(card.deleted_at)} и не учитывается в остатках.</strong></div>
                    {actions.restore && <button type="button" className="btn dds-op__btn" disabled={restoring} onClick={restore}>Восстановить перевод</button>}
                </div>
            )}
            {canWrite && card.deleted_at === null && card.edit_blocked_reason !== null && <div className="dds-op__banner dds-op__banner--info" role="note">{card.edit_blocked_reason}</div>}

            <div className="dds-op__main">
                <div className="vf-cx-2">
                <LegCard title="Списание" leg={card.source} />
                <LegCard title="Поступление" leg={card.target} />
                </div>
                <section className="dds-card" aria-labelledby="cash-transfer-details-title">
                    <h2 className="dds-card__title" id="cash-transfer-details-title">Сведения</h2>
                    <dl className="dds-info vf-cx-dl">
                        {card.rate !== null && <div><dt>Эффективный курс</dt><dd>{rateText(card.rate)}<div className="text-muted">Рассчитан по фактическим суммам</div></dd></div>}
                        <div><dt>Примечание</dt><dd className="text-break">{card.description || '—'}</dd></div>
                    </dl>
                </section>
            </div>

            <div className="dds-op__bar">
                <span className="dds-op__status" />
                <a href={ROUTES.index} className="btn dds-op__btn">К операциям ДДС</a>
            </div>
            {deleting && (
                <ConfirmDialog
                    title="Удалить перевод?"
                    text="Перевод и обе связанные операции исчезнут из остатков и отчёта о движении денег. Их можно восстановить в «Удалённых переводах»."
                    confirmLabel="Удалить"
                    busyLabel="Удаляю…"
                    confirmClass="btn-danger"
                    onConfirm={() => api.remove(card.id).then(() => {
                        leaveNotice('Перевод и обе связанные операции удалены.');
                        window.location.assign(ROUTES.deletedTransfers);
                    }, (error: unknown) => {
                        refused.current = true;
                        throw error;
                    })}
                    onClose={() => {
                        setDeleting(false);
                        // После отказа: перевод могли удалить в другой вкладке.
                        if (refused.current) {
                            refused.current = false;
                            onReload();
                        }
                    }}
                />
            )}
        </div>
    );
}

function LegCard({ title, leg }: { title: string; leg: Leg }): JSX.Element {
    const id = `cash-transfer-leg-${leg.transaction_id}`;

    return (
        <section className="dds-card" aria-labelledby={id}>
            <h2 className="dds-card__title" id={id}>{title}</h2>
            <dl className="dds-info vf-cx-dl">
                <div><dt>Счёт</dt><dd>{leg.account.name}</dd></div>
                <div><dt>Сумма</dt><dd><strong>{money(leg.amount, leg.currency)}</strong></dd></div>
                <div><dt>Техническая статья</dt><dd>{leg.category.join(' / ') || '—'}</dd></div>
                <div><dt>Операция ДДС</dt><dd><a href={ROUTES.show(leg.transaction_id)}>Открыть операцию<span className="visually-hidden"> «{title}»</span></a></dd></div>
            </dl>
        </section>
    );
}

import { ConfirmDialog } from '../transactions-list/TransactionDialogs';
import { money } from './money';
import type { Card } from './operation.api';

/** Направление с суммой, «Из выписки», «Удалена». */
export function Badges({ card }: { card: Card }): JSX.Element {
    const inflow = card.direction === 'INFLOW';

    return (
        <>
            <span className={`dds-badge dds-badge--${inflow ? 'in' : 'out'}`}>{inflow ? 'Приток +' : 'Отток −'}{money(card.amount, card.currency)}</span>
            {card.source.from_bank && <span className="dds-badge dds-badge--bank">Из выписки</span>}
            {card.deleted_at !== null && <span className="dds-badge dds-badge--deleted">Удалена</span>}
        </>
    );
}

export interface DeletedBannerProps {
    card: Card;
    note?: string;
    onRestore: () => void;
}

export function DeletedBanner({ card, note, onRestore }: DeletedBannerProps): JSX.Element | null {
    if (card.deleted_at === null) {
        return null;
    }

    return (
        <div className="dds-op__banner dds-op__banner--warn" role="status">
            <div><strong>Операция удалена и не учитывается в остатках.</strong> {note}</div>
            {card.actions.restore && <button type="button" className="btn dds-op__btn" onClick={onRestore}>Восстановить</button>}
        </div>
    );
}

export interface DeleteDialogProps {
    card: Card;
    onConfirm: () => Promise<void>;
    onClose: () => void;
}

export function DeleteDialog({ card, onConfirm, onClose }: DeleteDialogProps): JSX.Element {
    const documents = card.documents.length > 0 ? ` Документы ОПиУ (${card.documents.length}) останутся без изменений.` : '';

    return (
        <ConfirmDialog
            title="Удалить операцию?"
            text={`Операция исчезнет из остатков и отчёта о движении денег.${documents} Операцию можно восстановить во вкладке «Удалённые».`}
            confirmLabel="Удалить"
            confirmClass="btn-danger"
            onConfirm={onConfirm}
            onClose={onClose}
        />
    );
}

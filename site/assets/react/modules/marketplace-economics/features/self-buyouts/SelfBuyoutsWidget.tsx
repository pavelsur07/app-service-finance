import { useState } from 'react';
import { ApiError } from '@/api/client';
import { Modal } from '@/react/shared/ui/Modal';
import { SelfBuyoutFormModal } from './SelfBuyoutFormModal';
import { SelfBuyoutHistoryModal } from './SelfBuyoutHistoryModal';
import { SelfBuyoutImportModal } from './SelfBuyoutImportModal';
import { SelfBuyoutsView } from './SelfBuyoutsView';
import { day } from './format';
import { formFromHint, formFromRow, listingTitle } from './selfBuyouts';
import type { FormValues } from './selfBuyouts';
import type { SelfBuyout, SelfBuyoutsPageProps } from './self-buyouts.types';
import { useSelfBuyouts } from './useSelfBuyouts';

type Dialog = { kind: 'add'; initial: FormValues } | { kind: 'edit'; row: SelfBuyout } | { kind: 'delete'; row: SelfBuyout } | { kind: 'import' } | { kind: 'history' } | null;

/** Остров «Самовыкупы»: данные и запись — в `useSelfBuyouts`, окна — здесь, разметка списка — во View. */
export function SelfBuyoutsWidget(props: SelfBuyoutsPageProps): JSX.Element {
    const data = useSelfBuyouts(props);
    const [dialog, setDialog] = useState<Dialog>(null);
    const close = (): void => setDialog(null);
    const canWrite = props.canWrite;

    return (
        <>
            <SelfBuyoutsView
                hints={data.hints}
                period={data.period}
                page={data.page}
                loading={data.loading}
                error={data.error}
                invalid={data.invalid}
                setPeriod={data.setPeriod}
                setPage={data.setPage}
                hrefForPage={data.hrefForPage}
                reload={data.reload}
                routes={props.routes}
                canWrite={canWrite}
                channelLabels={props.channelLabels}
                onAdd={() => setDialog({ kind: 'add', initial: { id: null, listing: null, date: props.today, quantity: '1', agentFee: '', salePrice: '', purpose: 'promotion' } })}
                onMark={(hint) => setDialog({ kind: 'add', initial: formFromHint(hint) })}
                onImport={() => setDialog({ kind: 'import' })}
                onHistory={() => setDialog({ kind: 'history' })}
                onEdit={(row) => setDialog({ kind: 'edit', row })}
                onDelete={(row) => setDialog({ kind: 'delete', row })}
            />
            {canWrite && (dialog?.kind === 'add' || dialog?.kind === 'edit') && (
                <SelfBuyoutFormModal
                    initial={dialog.kind === 'edit' ? formFromRow(dialog.row) : dialog.initial}
                    editing={dialog.kind === 'edit'}
                    today={props.today}
                    channelLabels={props.channelLabels}
                    searchListings={data.searchListings}
                    loadSales={data.loadSales}
                    onSave={data.save}
                    onClose={close}
                />
            )}
            {canWrite && dialog?.kind === 'import' && (
                <SelfBuyoutImportModal channelLabels={props.channelLabels} templateHref={props.routes.template} preview={data.preview} onSave={data.save} onClose={close} />
            )}
            {dialog?.kind === 'history' && <SelfBuyoutHistoryModal href={props.routes.history} channelLabels={props.channelLabels} onClose={close} />}
            {canWrite && dialog?.kind === 'delete' && (
                <DeleteDialog row={dialog.row} channelLabels={props.channelLabels} onDelete={() => data.remove(dialog.row.id)} onClose={close} />
            )}
        </>
    );
}

interface DeleteDialogProps {
    row: SelfBuyout;
    channelLabels: Readonly<Record<string, string>>;
    onDelete: () => Promise<void>;
    onClose: () => void;
}

/** Подтверждение удаления отметки: экономика дня пересчитается без неё. */
function DeleteDialog({ row, channelLabels, onDelete, onClose }: DeleteDialogProps): JSX.Element {
    const [busy, setBusy] = useState(false);
    const [failure, setFailure] = useState<string | null>(null);
    const remove = (): void => {
        setBusy(true);
        setFailure(null);
        onDelete().then(onClose, (e: unknown) => {
            setFailure(e instanceof ApiError ? e.message : 'Не удалось удалить отметку.');
            setBusy(false);
        });
    };

    return (
        <Modal
            title="Удалить самовыкуп?"
            onClose={onClose}
            busy={busy}
            footer={(
                <>
                    <button type="button" className="btn" disabled={busy} onClick={onClose}>Отмена</button>
                    <button type="button" className="btn btn-danger" disabled={busy} onClick={remove}>{busy ? 'Удаляем…' : 'Удалить'}</button>
                </>
            )}
        >
            {failure !== null && <div className="alert alert-danger" role="alert">{failure}</div>}
            <p className="mb-0">
                {listingTitle(row.listing, channelLabels).title}, {day(row.date)} — {row.quantity} шт. Продажи этого дня снова
                будут считаться обычными.
            </p>
        </Modal>
    );
}

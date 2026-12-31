import { useState } from 'react';
import type { FormEvent } from 'react';
import { Modal } from '@/react/shared/ui/Modal';
import { errorText } from '@/react/shared/ui/Notice';
import { rebuildBalances } from './accounts.api';

export interface RebuildDialogProps {
    csrfToken: string;
    onDone: () => void;
    onClose: () => void;
}

/** Восстановление остатков из журнала: основание обязательно, оно попадает в историю книги. */
export function RebuildDialog({ csrfToken, onDone, onClose }: RebuildDialogProps): JSX.Element {
    const [reason, setReason] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const submit = (event: FormEvent): void => {
        event.preventDefault();
        if (busy || reason.trim() === '') {
            return;
        }
        setBusy(true);
        setError(null);
        rebuildBalances(reason.trim(), csrfToken).then(onDone, (e: unknown) => {
            setBusy(false);
            setError(errorText(e));
        });
    };

    return (
        <Modal
            title="Восстановить остатки из журнала?"
            onClose={onClose}
            busy={busy}
            footer={
                <>
                    <button type="button" className="btn" disabled={busy} onClick={onClose}>Отмена</button>
                    <button type="submit" form="balance-rebuild-form" className="btn btn-primary" disabled={busy || reason.trim() === ''}>{busy ? 'Восстанавливаю…' : 'Восстановить'}</button>
                </>
            }
        >
            <form id="balance-rebuild-form" onSubmit={submit}>
                <p>Сервис сверит сохранённые остатки с проведёнными документами и пересчитает их. Документы не изменятся.</p>
                <label className="form-label" htmlFor="rebuild-reason">Основание<span className="vf-docform-req" aria-hidden="true">*</span></label>
                <input id="rebuild-reason" type="text" className="form-control" autoComplete="off" required maxLength={500} disabled={busy} placeholder="Например: расхождение после сбоя" value={reason} onChange={(e) => setReason(e.target.value)} data-autofocus />
                {error !== null && <div className="alert alert-danger mt-3 mb-0" role="alert">{error}</div>}
            </form>
        </Modal>
    );
}

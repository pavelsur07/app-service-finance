import { FieldError } from '@/react/shared/ui/FieldError';
import { useState } from 'react';
import type { FormEvent } from 'react';
import { creationKey } from '@/react/shared/lib/creationKey';
import { fieldFailure } from '@/react/shared/lib/fieldFailure';
import { cn } from '@/react/shared/lib/cn';
import { Modal } from '@/react/shared/ui/Modal';
import { isConflict, ReloadLink } from './ReloadLink';
import { reverseDocument } from './document.api';
import type { DocumentData } from './document.types';

type Field = 'date' | 'reason';

export interface ReversalDialogProps {
    document: Pick<DocumentData, 'id' | 'date'>;
    today: string;
    csrfToken: string;
    onDone: (id: string) => void;
    onClose: () => void;
}

/** Сторно: дата и причина. Ключ повтора — один на открытое окно. */
export function ReversalDialog({ document, today, csrfToken, onDone, onClose }: ReversalDialogProps): JSX.Element {
    const [requestKey] = useState(creationKey);
    const [date, setDate] = useState(today);
    const [reason, setReason] = useState('');
    const [busy, setBusy] = useState(false);
    const [conflict, setConflict] = useState(false);
    const [failure, setFailure] = useState<ReturnType<typeof fieldFailure<Field>>>({ message: null, fields: {} });
    const submit = (event: FormEvent): void => {
        event.preventDefault();
        if (busy) {
            return;
        }
        const fields: Partial<Record<Field, string>> = {
            ...(date === '' ? { date: 'Укажите дату.' } : date < document.date ? { date: 'Дата не может быть раньше даты документа.' } : date > today ? { date: 'Дата не может быть позже сегодняшней.' } : {}),
            ...(reason.trim() === '' ? { reason: 'Укажите причину.' } : {}),
        };
        setFailure({ message: null, fields });
        if (Object.keys(fields).length > 0) {
            return;
        }
        setBusy(true);
        reverseDocument(document.id, { date, reason: reason.trim(), requestKey }, csrfToken).then(
            ({ id }) => onDone(id),
            (error: unknown) => {
                setBusy(false);
                setConflict(isConflict(error));
                setFailure(fieldFailure<Field>(error, ['date', 'reason'], 'Не удалось провести сторно. Попробуйте ещё раз.'));
            },
        );
    };
    const { fields, message } = failure;

    return (
        <Modal
            title="Оформить сторно?"
            onClose={onClose}
            busy={busy}
            footer={
                <>
                    <button type="button" className="btn" disabled={busy} onClick={onClose}>Отмена</button>
                    <button type="submit" form="balance-reversal-form" className="btn btn-primary" disabled={busy}>{busy ? 'Провожу…' : 'Провести сторно'}</button>
                </>
            }
        >
            <form id="balance-reversal-form" noValidate onSubmit={submit}>
                <p>Создадим и сразу проведём обратный документ: остатки вернутся, а этот документ получит отметку «Сторнирован».</p>
                <fieldset disabled={busy}>
                    <div className="mb-3">
                        <label className="form-label" htmlFor="reversal-date">Дата сторно<span className="vf-docform-req" aria-hidden="true">*</span></label>
                        <input id="reversal-date" type="date" className={cn('form-control', fields.date !== undefined && 'is-invalid')} aria-invalid={fields.date !== undefined} aria-describedby={fields.date === undefined ? undefined : 'reversal-date-error'} min={document.date} max={today} value={date} onChange={(event) => setDate(event.target.value)} />
                        {fields.date !== undefined && <FieldError id="reversal-date-error">{fields.date}</FieldError>}
                        <div className="form-hint">Не раньше даты документа и в открытом периоде.</div>
                    </div>
                    <label className="form-label" htmlFor="reversal-reason">Причина<span className="vf-docform-req" aria-hidden="true">*</span></label>
                    <textarea id="reversal-reason" rows={2} className={cn('form-control', fields.reason !== undefined && 'is-invalid')} aria-invalid={fields.reason !== undefined} aria-describedby={fields.reason === undefined ? undefined : 'reversal-reason-error'} placeholder="Например: ошибка в сумме" value={reason} onChange={(event) => setReason(event.target.value)} data-autofocus />
                    {fields.reason !== undefined && <FieldError id="reversal-reason-error">{fields.reason}</FieldError>}
                </fieldset>
                {message !== null && <div className="alert alert-danger mt-3 mb-0" role="alert"><div>{message}{conflict && <ReloadLink />}</div></div>}
            </form>
        </Modal>
    );
}

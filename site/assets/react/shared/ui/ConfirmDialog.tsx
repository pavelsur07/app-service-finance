import { useState } from 'react';
import { Modal } from './Modal';
import { errorText } from './Notice';

export interface ConfirmDialogProps {
    title?: string;
    text: string;
    confirmLabel: string;
    /** «Отключаю…» — подпись кнопки на время запроса. */
    busyLabel: string;
    confirmClass: string;
    /** Запрос; ошибка показывается в окне, успех закрывает его. */
    onConfirm: () => Promise<void>;
    onClose: () => void;
}

/** Окно «Подтверждение» как `_confirm_modal.html.twig`: «Отмена» и кнопка действия. */
export function ConfirmDialog({ title = 'Подтверждение', text, confirmLabel, busyLabel, confirmClass, onConfirm, onClose }: ConfirmDialogProps): JSX.Element {
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const confirm = (): void => {
        setBusy(true);
        setError(null);
        onConfirm().then(onClose, (e: unknown) => {
            setBusy(false);
            setError(errorText(e));
        });
    };

    return (
        <Modal
            title={title}
            onClose={onClose}
            busy={busy}
            footer={
                <>
                    <button type="button" className="btn" disabled={busy} onClick={onClose}>Отмена</button>
                    <button type="button" className={`btn ${confirmClass}`} disabled={busy} onClick={confirm} data-autofocus>{busy ? busyLabel : confirmLabel}</button>
                </>
            }
        >
            <p className="mb-0">{text}</p>
            {error !== null && <div className="alert alert-danger mt-3 mb-0" role="alert">{error}</div>}
        </Modal>
    );
}

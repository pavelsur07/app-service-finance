import { useState } from 'react';
import { Modal } from '@/react/shared/ui/Modal';
import { errorText } from '@/react/shared/ui/Notice';
import { setArchived } from './accounts.api';
import type { AccountRow } from './accounts.types';

export interface ArchiveDialogProps {
    account: AccountRow;
    /** Остаток с символом валюты; null — ноль. */
    balance: string | null;
    csrfToken: string;
    onDone: () => void;
    onClose: () => void;
}

/** Архив и возврат. Ненулевой остаток не мешает архивации, но о нём предупреждаем. */
export function ArchiveDialog({ account, balance, csrfToken, onDone, onClose }: ArchiveDialogProps): JSX.Element {
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const archive = !account.archived;
    const verb = archive ? 'Архивировать' : 'Вернуть из архива';
    const confirm = (): void => {
        setBusy(true);
        setError(null);
        setArchived(account.id, archive, csrfToken).then(onDone, (e: unknown) => {
            setBusy(false);
            setError(errorText(e));
        });
    };

    return (
        <Modal
            title={`${verb} «${account.name}»?`}
            onClose={onClose}
            busy={busy}
            footer={
                <>
                    <button type="button" className="btn" disabled={busy} onClick={onClose}>Отмена</button>
                    <button type="button" className="btn btn-primary" disabled={busy} onClick={confirm} data-autofocus>{verb}</button>
                </>
            }
        >
            {archive ? 'Счёт нельзя будет выбрать в новых документах. История и остаток сохранятся.' : 'Счёт снова можно будет выбрать в документах.'}
            {archive && balance !== null && <div className="vf-cat-warn mt-3">На счёте остаток {balance}. Он останется в балансе, но провести по счёту новый документ не получится, пока счёт в архиве.</div>}
            {error !== null && <div className="alert alert-danger mt-3 mb-0" role="alert">{error}</div>}
        </Modal>
    );
}

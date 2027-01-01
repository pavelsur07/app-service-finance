import { useId, useState } from 'react';
import { ApiError } from '@/api/client';
import { Modal } from '@/react/shared/ui/Modal';
import type { CashApi } from './transactions.api';
import type { CreateFromResult } from './transactions.types';

export interface CreateDocumentDialogProps {
    api: CashApi;
    id: string;
    /** Дата оплаты `ГГГГ-ММ-ДД`. */
    paidAt: string;
    /** Документ создан. */
    onCreated: (result: CreateFromResult) => void;
    onClose: () => void;
}

/** «Создать документ ОПиУ»: месяц расхода, затем подтверждение, если у статьи ДДС нет статьи ОПиУ. */
export function CreateDocumentDialog({ api, id, paidAt, onCreated, onClose }: CreateDocumentDialogProps): JSX.Element {
    const field = useId();
    const paidMonth = paidAt.slice(0, 7);
    const [month, setMonth] = useState(paidMonth);
    const [warning, setWarning] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const valid = /^\d{4}-\d{2}$/.test(month);
    const create = (): void => {
        setBusy(true);
        setError(null);
        api.createFrom(id, warning !== null, month === paidMonth ? null : month).then((result) => {
            if (result.needs_confirmation) {
                setWarning(result.warning_message ?? '');
                setBusy(false);

                return;
            }
            onClose();
            onCreated(result);
        }, (e: unknown) => {
            setBusy(false);
            setError(e instanceof ApiError && e.status !== 0 ? e.message : 'Не удалось выполнить запрос. Попробуйте ещё раз.');
        });
    };

    return (
        <Modal
            title={warning === null ? 'Создать документ ОПиУ' : <><i className="ti ti-alert-triangle text-warning me-2" aria-hidden="true" />Создание без маппинга категории ОПиУ</>}
            onClose={onClose}
            busy={busy}
            footer={
                <>
                    <button type="button" className="btn" disabled={busy} onClick={onClose}>Отмена</button>
                    <button type="button" className={`btn ${warning === null ? 'btn-primary' : 'btn-warning'}`} disabled={busy || !valid} onClick={create} data-autofocus>{busy ? 'Создаю…' : warning === null ? 'Создать' : 'Продолжить'}</button>
                </>
            }
        >
            {warning !== null ? <p className="mb-0 text-secondary">{warning}</p> : (
                <>
                    <label className="form-label" htmlFor={field}>Месяц расхода или дохода</label>
                    <input id={field} type="month" className="form-control" value={month} disabled={busy} onChange={(event) => setMonth(event.target.value)} />
                    <div className="form-hint mt-1">{month === paidMonth ? 'Документ получит дату оплаты. Если деньги относятся к другому месяцу, выберите его.' : 'Документ получит последний день выбранного месяца. Дата оплаты в ДДС не изменится.'}</div>
                </>
            )}
            {error !== null && <div className="alert alert-danger mt-3 mb-0" role="alert">{error}</div>}
        </Modal>
    );
}

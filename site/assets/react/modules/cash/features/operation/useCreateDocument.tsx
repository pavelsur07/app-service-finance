import { useRef, useState } from 'react';
import { ConfirmDialog } from '../transactions-list/TransactionDialogs';
import type { CashApi } from '../transactions-list/transactions.api';
import { LINKS } from './operation.api';

export interface CreateDocument {
    start: () => void;
    busy: boolean;
    /** Подтверждение «без маппинга категории ОПиУ» — то же, что в списке операций. */
    dialog: JSX.Element | null;
}

/** «Создать документ ОПиУ»: создаёт на остаток и ведёт на правку документа. */
export function useCreateDocument(api: CashApi, id: string, onError: (error: unknown) => void): CreateDocument {
    const [warning, setWarning] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const inFlight = useRef(false);

    const create = (confirmed: boolean): Promise<void> => api.createFrom(id, confirmed).then((result) => {
        if (result.needs_confirmation) {
            setWarning(result.warning_message ?? '');

            return;
        }
        const href = result.redirect ?? (result.document_id === undefined ? null : LINKS.documentEdit(result.document_id));
        if (href !== null) {
            window.location.assign(href);
        }
    });

    return {
        busy,
        start: () => {
            if (inFlight.current) {
                return;
            }
            inFlight.current = true;
            setBusy(true);
            create(false).catch(onError).finally(() => {
                inFlight.current = false;
                setBusy(false);
            });
        },
        dialog: warning === null ? null : (
            <ConfirmDialog
                icon
                title="Создание без маппинга категории ОПиУ"
                text={warning}
                confirmLabel="Продолжить"
                confirmClass="btn-warning"
                onConfirm={() => create(true)}
                onClose={() => setWarning(null)}
            />
        ),
    };
}

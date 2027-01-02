import { useState } from 'react';
import { CreateDocumentDialog } from '../transactions-list/CreateDocumentDialog';
import type { CashApi } from '../transactions-list/transactions.api';
import { LINKS } from './operation.api';

export interface CreateDocument {
    start: () => void;
    busy: boolean;
    /** Окно выбора месяца — то же, что в списке операций. */
    dialog: JSX.Element | null;
}

/** «Создать документ ОПиУ»: создаёт на остаток и ведёт на правку документа. */
export function useCreateDocument(api: CashApi, id: string, paidAt: string): CreateDocument {
    const [open, setOpen] = useState(false);

    return {
        busy: open,
        start: () => setOpen(true),
        dialog: !open ? null : (
            <CreateDocumentDialog
                api={api}
                id={id}
                paidAt={paidAt}
                onCreated={(result) => {
                    const href = result.redirect ?? (result.document_id === undefined ? null : LINKS.documentEdit(result.document_id));
                    if (href !== null) {
                        window.location.assign(href);
                    }
                }}
                onClose={() => setOpen(false)}
            />
        ),
    };
}

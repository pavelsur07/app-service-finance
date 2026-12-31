import type { ReactNode } from 'react';
import { NoticeBar } from '@/react/shared/ui/Notice';
import type { Notice } from '@/react/shared/ui/Notice';
import { ROUTES } from './counterparties.api';

export interface CounterpartyShellProps {
    title: ReactNode;
    /** Последняя крошка; у списка не задаётся — крошка «Контрагенты» и есть последняя. */
    current?: string;
    lead?: string;
    actions?: ReactNode;
    notice?: Notice | null;
    onNoticeClose?: () => void;
    children: ReactNode;
}

/** Шапка страниц справочника: путь, заголовок, действия и итог. */
export function CounterpartyShell({ title, current, lead, actions, notice = null, onNoticeClose = () => undefined, children }: CounterpartyShellProps): JSX.Element {
    return (
        <>
            <div className="vf-page-head">
                <div className="vf-page-head__title">
                    <nav aria-label="Путь">
                        <ol className="breadcrumb">
                            <li className="breadcrumb-item">Справочники</li>
                            {current === undefined
                                ? <li className="breadcrumb-item active" aria-current="page">Контрагенты</li>
                                : <li className="breadcrumb-item"><a href={ROUTES.index}>Контрагенты</a></li>}
                            {current !== undefined && <li className="breadcrumb-item active text-break" aria-current="page">{current}</li>}
                        </ol>
                    </nav>
                    <h1>{title}</h1>
                    {lead !== undefined && <p className="vf-page-head__lead">{lead}</p>}
                </div>
                {actions !== undefined && <div className="btn-list flex-shrink-1 d-print-none">{actions}</div>}
            </div>
            <NoticeBar notice={notice} onClose={onNoticeClose} />
            {children}
        </>
    );
}

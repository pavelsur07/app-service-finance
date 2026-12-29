import type { ReactNode } from 'react';
import { NoticeBar } from '@/react/shared/ui/Notice';
import type { Notice } from '@/react/shared/ui/Notice';
import { OperationsTabs } from '../transactions-list/OperationsTabs';
import type { OperationsTab } from '../transactions-list/OperationsTabs';
import { ROUTES } from '../transactions-list/transactions.api';

export interface PageShellProps {
    tab: OperationsTab;
    title: string;
    lead: string;
    actions?: ReactNode;
    notice?: Notice | null;
    onNoticeClose?: () => void;
    children: ReactNode;
}

/** Шапка и карточка с вкладками — как у списка «Операции ДДС». */
export function PageShell({ tab, title, lead, actions, notice = null, onNoticeClose = () => undefined, children }: PageShellProps): JSX.Element {
    return (
        <>
            <div className="vf-ops-head">
                <div className="vf-ops-head__title">
                    <nav aria-label="Путь">
                        <ol className="breadcrumb">
                            <li className="breadcrumb-item">Деньги</li>
                            <li className="breadcrumb-item"><a href={ROUTES.index}>Операции ДДС</a></li>
                            <li className="breadcrumb-item active" aria-current="page">{title}</li>
                        </ol>
                    </nav>
                    <h1>{title}</h1>
                    <p className="vf-ops-head__lead">{lead}</p>
                </div>
                {actions !== undefined && <div className="btn-list d-print-none">{actions}</div>}
            </div>
            <NoticeBar notice={notice} onClose={onNoticeClose} />
            <div className="card cashflow-ops vf-ops mb-4">
                <OperationsTabs active={tab} />
                {children}
            </div>
        </>
    );
}

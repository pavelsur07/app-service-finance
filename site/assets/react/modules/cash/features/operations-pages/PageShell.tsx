import { PageHeader } from '@/react/shared/ui/PageHeader';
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
            <PageHeader
                breadcrumbs={['Деньги', <a href={ROUTES.index}>Операции ДДС</a>, title]}
                title={title}
                lead={lead}
            >
                {actions !== undefined && <div className="btn-list d-print-none">{actions}</div>}
            </PageHeader>
            <NoticeBar notice={notice} onClose={onNoticeClose} />
            <div className="card cashflow-ops vf-ops mb-4">
                <OperationsTabs active={tab} />
                {tab === 'deleted' && (
                    <nav className="vf-cx-h" aria-label="Вид удалённых записей">
                        <div className="vf-seg">
                            {[[ROUTES.deleted, 'Операции'], [ROUTES.deletedTransfers, 'Переводы']].map(([href, label]) => {
                                const active = window.location.pathname === href;
                                return <a key={href} href={href} className={active ? 'active' : undefined} aria-current={active ? 'page' : undefined}>{label}</a>;
                            })}
                        </div>
                    </nav>
                )}
                {children}
            </div>
        </>
    );
}

import { PageHeader } from '@/react/shared/ui/PageHeader';
import type { ReactNode } from 'react';
import { NoticeBar } from '@/react/shared/ui/Notice';
import type { Notice } from '@/react/shared/ui/Notice';
import { ROUTES } from '../transactions-list/transactions.api';
import type { ImportProblem } from './import';

export interface ImportShellProps {
    title: string;
    lead?: ReactNode;
    actions?: ReactNode;
    notice?: Notice | null;
    onNoticeClose?: () => void;
    children: ReactNode;
}

/** Шапка страниц импорта: путь, заголовок, действия и сообщение. */
export function ImportShell({ title, lead, actions, notice = null, onNoticeClose = () => undefined, children }: ImportShellProps): JSX.Element {
    return (
        <>
            <PageHeader
                breadcrumbs={['Деньги', <a href={ROUTES.index}>Операции ДДС</a>, title]}
                title={title}
                lead={lead}
                breakLead
            >
                {actions !== undefined && <div className="btn-list d-print-none">{actions}</div>}
            </PageHeader>
            <NoticeBar notice={notice} onClose={onNoticeClose} />
            {children}
        </>
    );
}

/** Шаг не подходит к загруженному файлу: причина и куда идти. */
export function ProblemCard({ problem, onReload }: { problem: ImportProblem; onReload: () => void }): JSX.Element {
    return (
        <div className="alert alert-warning" role="alert">
            <div>{problem.text}</div>
            <div className="mt-2">
                {problem.action === 'reload'
                    ? <button type="button" className="btn btn-sm" onClick={onReload}>Открыть заново</button>
                    : <a href={problem.action.href} className="btn btn-sm">{problem.action.label}</a>}
            </div>
        </div>
    );
}

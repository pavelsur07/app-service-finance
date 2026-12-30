import type { ReactNode } from 'react';
import { NoticeBar } from '@/react/shared/ui/Notice';
import type { Notice } from '@/react/shared/ui/Notice';
import { ROUTES } from './cashflowCategories.api';

export interface CategoryShellProps {
    title: string;
    lead?: string;
    actions?: ReactNode;
    notice?: Notice | null;
    onNoticeClose?: () => void;
    children: ReactNode;
}

/** Шапка страниц раздела, кроме списка: путь, заголовок, действия и сообщение. */
export function CategoryShell({ title, lead, actions, notice = null, onNoticeClose = () => undefined, children }: CategoryShellProps): JSX.Element {
    return (
        <>
            <div className="vf-ops-head">
                <div className="vf-ops-head__title">
                    <nav aria-label="Путь">
                        <ol className="breadcrumb">
                            <li className="breadcrumb-item">Справочники</li>
                            <li className="breadcrumb-item"><a href={ROUTES.index}>Категории ДДС</a></li>
                            <li className="breadcrumb-item active" aria-current="page">{title}</li>
                        </ol>
                    </nav>
                    <h1 className="text-break">{title}</h1>
                    {lead !== undefined && <p className="vf-ops-head__lead">{lead}</p>}
                </div>
                {actions !== undefined && <div className="btn-list">{actions}</div>}
            </div>
            <NoticeBar notice={notice} onClose={onNoticeClose} />
            {children}
        </>
    );
}

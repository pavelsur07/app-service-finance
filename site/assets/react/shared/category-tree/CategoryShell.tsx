import type { ReactNode } from 'react';
import { NoticeBar } from '@/react/shared/ui/Notice';
import type { Notice } from '@/react/shared/ui/Notice';

export interface CategoryShellProps {
    /** Список статей раздела. */
    list: { href: string; label: string };
    title: string;
    lead?: string;
    actions?: ReactNode;
    notice?: Notice | null;
    onNoticeClose?: () => void;
    children: ReactNode;
}

/** Шапка страниц справочника статей, кроме списка: путь, заголовок, действия и сообщение. */
export function CategoryShell({ list, title, lead, actions, notice = null, onNoticeClose = () => undefined, children }: CategoryShellProps): JSX.Element {
    return (
        <>
            <div className="vf-ops-head">
                <div className="vf-ops-head__title">
                    <nav aria-label="Путь">
                        <ol className="breadcrumb">
                            <li className="breadcrumb-item">Справочники</li>
                            <li className="breadcrumb-item"><a href={list.href}>{list.label}</a></li>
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

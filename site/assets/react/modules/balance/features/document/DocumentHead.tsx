import type { ReactNode } from 'react';
import { DropdownMenu } from '@/react/shared/ui/DropdownMenu';
import { PAGES } from './document.api';

export interface DocumentHeadProps {
    title: string;
    lead: string;
    status: 'draft' | 'posted' | null;
    reversed?: boolean;
    /** id сохранённого документа — для меню «⋯». */
    documentId: string | null;
    onDelete?: () => void;
    /** Кнопки перед меню. */
    children?: ReactNode;
}

/** Путь, заголовок со статусом и действия документа. */
export function DocumentHead({ title, lead, status, reversed = false, documentId, onDelete, children }: DocumentHeadProps): JSX.Element {
    return (
        <div className="vf-page-head vf-bd-head">
            <div className="vf-page-head__title">
                <nav aria-label="Путь">
                    <ol className="breadcrumb">
                        <li className="breadcrumb-item"><a href={PAGES.balance}>Баланс</a></li>
                        <li className="breadcrumb-item"><a href={PAGES.journal}>Документы</a></li>
                        <li className="breadcrumb-item active" aria-current="page">{title}</li>
                    </ol>
                </nav>
                <div className="vf-bd-title">
                    <h1 className="page-title d-block">{title}</h1>
                    {status !== null && <span className={`badge vf-status ${status === 'posted' ? 'bg-green-lt' : 'bg-secondary-lt'}`}>{status === 'posted' ? 'Проведён' : 'Черновик'}</span>}
                    {reversed && <span className="badge vf-status bg-yellow-lt">Сторнирован</span>}
                </div>
                <p className="vf-page-head__lead">{lead}</p>
            </div>
            {documentId !== null && (
                <div className="btn-list">
                    {children}
                    <div className="vf-bd-menuwrap">
                        <DropdownMenu label={<i className="ti ti-dots" aria-hidden="true" />} buttonClassName="btn vf-ops-icon" ariaLabel="Действия с документом">
                            {(close) => (
                                <>
                                    <a className="dropdown-item" role="menuitem" href={PAGES.history(documentId)}><i className="ti ti-history me-2" aria-hidden="true" />История документа</a>
                                    {onDelete !== undefined && <button type="button" className="dropdown-item text-danger" role="menuitem" onClick={() => { close(); onDelete(); }}><i className="ti ti-trash me-2" aria-hidden="true" />Удалить черновик</button>}
                                </>
                            )}
                        </DropdownMenu>
                    </div>
                </div>
            )}
        </div>
    );
}

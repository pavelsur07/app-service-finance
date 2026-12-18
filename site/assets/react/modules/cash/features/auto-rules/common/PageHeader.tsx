import type { ReactNode } from 'react';

export interface PageHeaderProps {
    title: ReactNode;
    pretitle?: string;
    actions?: ReactNode;
}

/** Шапка страницы как `partials/_page_header.html.twig` (Tabler). */
export function PageHeader({ title, pretitle, actions }: PageHeaderProps): JSX.Element {
    return (
        <div className="page-header d-print-none">
            <div className="container-xl">
                <div className="row g-2 align-items-center">
                    <div className="col">
                        {pretitle !== undefined && <div className="page-pretitle">{pretitle}</div>}
                        <h2 className="page-title">{title}</h2>
                    </div>
                    {actions !== undefined && <div className="col-auto ms-auto d-print-none">{actions}</div>}
                </div>
            </div>
        </div>
    );
}

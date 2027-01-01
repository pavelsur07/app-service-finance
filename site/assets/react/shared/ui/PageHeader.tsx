import type { ReactNode } from 'react';
import { cn } from '@/react/shared/lib/cn';

interface PageHeaderProps {
    breadcrumbs: readonly ReactNode[];
    title: ReactNode;
    lead?: ReactNode;
    breakLead?: boolean;
    children?: ReactNode;
}

/** Последний пункт пути — текущая страница. Действия остаются прямыми детьми шапки для flex и печати. */
export function PageHeader({ breadcrumbs, title, lead, breakLead, children }: PageHeaderProps): JSX.Element {
    return (
        <div className="vf-ops-head">
            <div className="vf-ops-head__title">
                <nav aria-label="Путь">
                    <ol className="breadcrumb">
                        {breadcrumbs.map((item, index) => {
                            const current = index === breadcrumbs.length - 1;
                            return (
                                <li key={index} className={cn('breadcrumb-item', current && 'active')} aria-current={current ? 'page' : undefined}>
                                    {item}
                                </li>
                            );
                        })}
                    </ol>
                </nav>
                <h1>{title}</h1>
                {lead != null && <p className={cn('vf-ops-head__lead', breakLead && 'text-break')}>{lead}</p>}
            </div>
            {children}
        </div>
    );
}

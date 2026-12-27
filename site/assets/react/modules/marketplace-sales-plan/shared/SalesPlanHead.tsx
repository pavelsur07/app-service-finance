import type { ReactNode } from 'react';

export interface SalesPlanHeadProps {
    lead: string;
    /** Кнопки справа. */
    children: ReactNode;
}

/** Шапка раздела в каркасе «Операций ДДС». */
export function SalesPlanHead({ lead, children }: SalesPlanHeadProps): JSX.Element {
    return (
        <div className="vf-ops-head">
            <div className="vf-ops-head__title">
                <nav aria-label="Путь">
                    <ol className="breadcrumb">
                        <li className="breadcrumb-item">Маркетплейсы</li>
                        <li className="breadcrumb-item active" aria-current="page">План-Факт продаж</li>
                    </ol>
                </nav>
                <h1>План-Факт продаж</h1>
                <p className="vf-ops-head__lead">{lead}</p>
            </div>
            <div className="btn-list d-print-none">{children}</div>
        </div>
    );
}

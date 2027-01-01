import { PageHeader } from '@/react/shared/ui/PageHeader';
import type { ReactNode } from 'react';

export interface SalesPlanHeadProps {
    lead: string;
    /** Кнопки справа. */
    children: ReactNode;
}

/** Шапка раздела в каркасе «Операций ДДС». */
export function SalesPlanHead({ lead, children }: SalesPlanHeadProps): JSX.Element {
    return (
        <PageHeader
            breadcrumbs={['Маркетплейсы', 'План-Факт продаж']}
            title="План-Факт продаж"
            lead={lead}
        >
            <div className="btn-list d-print-none">{children}</div>
        </PageHeader>
    );
}

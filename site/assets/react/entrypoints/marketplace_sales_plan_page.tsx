import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { PlanWidget } from '@/react/modules/marketplace-sales-plan/features/plan/PlanWidget';
import type { PlanPageProps } from '@/react/modules/marketplace-sales-plan/features/plan/plan.types';
import { ReportWidget } from '@/react/modules/marketplace-sales-plan/features/report/ReportWidget';
import type { ReportPageProps } from '@/react/modules/marketplace-sales-plan/features/report/report.types';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';
import '@/styles/pages/marketplace-economics.css';

/** Острова «План-Факт продаж» (templates/marketplace_sales_plan/index.html.twig): на странице — один. Только монтирование. */
const islands: Readonly<Record<string, (raw: string) => JSX.Element>> = {
    'marketplace-sales-plan-report': (raw) => <ReportWidget {...(JSON.parse(raw) as ReportPageProps)} />,
    'marketplace-sales-plan-plan': (raw) => <PlanWidget {...(JSON.parse(raw) as PlanPageProps)} />,
};

function mount(): void {
    for (const [name, render] of Object.entries(islands)) {
        const element = document.querySelector<HTMLElement>(`[data-island="${name}"]`);
        const raw = element?.dataset.props;
        if (!element || raw === undefined || element.dataset.mounted === '1') {
            continue;
        }
        element.dataset.mounted = '1';
        createRoot(element).render(
            <StrictMode>
                <ErrorBoundary widgetName="План-Факт продаж">{render(raw)}</ErrorBoundary>
            </StrictMode>,
        );
    }
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}

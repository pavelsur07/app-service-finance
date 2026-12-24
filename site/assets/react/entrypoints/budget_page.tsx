import '../../styles/pages/report-screen.css';
import '../../styles/pages/report-table.css';
import '../../styles/pages/budget-report.css';
import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { BudgetGridWidget } from '@/react/modules/budget/features/budget-grid/BudgetGridWidget';
import { PlanFactWidget } from '@/react/modules/budget/features/plan-fact/PlanFactWidget';
import type { PlanFactPageProps } from '@/react/modules/budget/features/plan-fact/plan-fact.types';
import { VersionsWidget } from '@/react/modules/budget/features/versions/VersionsWidget';
import type { VersionsPageProps, VersionPageProps } from '@/react/modules/budget/shared/budget-page.types';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="budget-page"]');
    const raw = element?.dataset.props;
    if (!element || raw === undefined || element.dataset.mounted === '1') return;
    element.dataset.mounted = '1';
    const props = JSON.parse(raw) as VersionsPageProps | VersionPageProps | PlanFactPageProps;
    createRoot(element).render(
        <StrictMode>
            <ErrorBoundary widgetName="Бюджет ОПиУ">
                {props.page === 'versions' && <VersionsWidget {...props} />}
                {props.page === 'version' && <BudgetGridWidget {...props} />}
                {props.page === 'plan-fact' && <PlanFactWidget {...props} />}
            </ErrorBoundary>
        </StrictMode>,
    );
}

if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', mount);
else mount();

import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';
import { CashflowWidget } from '@/react/modules/finance/features/cashflow-report/CashflowWidget';
import type { ReportProps } from '@/react/modules/finance/features/cashflow-report/CashflowView';

const root = document.querySelector<HTMLElement>('[data-island="cashflow-report"]');
const toolbar = document.querySelector<HTMLElement>('[data-cashflow-filters]');
if (root?.dataset.props && toolbar) {
    const props = JSON.parse(root.dataset.props) as ReportProps;
    createRoot(root).render(
        <StrictMode>
            <ErrorBoundary widgetName="Отчёт ДДС">
                <CashflowWidget {...props} toolbar={toolbar} />
            </ErrorBoundary>
        </StrictMode>,
    );
}

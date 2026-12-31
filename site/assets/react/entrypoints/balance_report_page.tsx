import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { ReportWidget } from '@/react/modules/balance/features/report/ReportWidget';
import type { ReportPageProps } from '@/react/modules/balance/features/report/report.types';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

/** Остров `balance-report` на странице «Баланс» (templates/balance/index.html.twig). Только монтирование. */
function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="balance-report"]');
    const raw = element?.dataset.props;
    if (!element || raw === undefined || element.dataset.mounted === '1') {
        return;
    }
    element.dataset.mounted = '1';
    const props = JSON.parse(raw) as ReportPageProps;
    const slots = {
        lead: document.querySelector<HTMLElement>('[data-report-lead]'),
        actions: document.querySelector<HTMLElement>('[data-report-actions]'),
    };

    createRoot(element).render(
        <StrictMode>
            <ErrorBoundary widgetName="Баланс">
                <ReportWidget {...props} slots={slots} />
            </ErrorBoundary>
        </StrictMode>,
    );
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}

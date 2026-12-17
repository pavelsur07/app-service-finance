import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import type { PlReportPageProps } from '@/react/modules/finance/features/pl-report/pl-report.types';
import { PlReportWidget } from '@/react/modules/finance/features/pl-report/PlReportWidget';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

/** Остров `pl-report` на странице отчёта ОПиУ (templates/finance/report/preview.html.twig). Только монтирование. */
function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="pl-report"]');
    const raw = element?.dataset.props;
    if (!element || raw === undefined || element.dataset.mounted === '1') {
        return;
    }
    element.dataset.mounted = '1';
    const props = JSON.parse(raw) as PlReportPageProps;

    createRoot(element).render(
        <StrictMode>
            <ErrorBoundary widgetName="Отчёт о прибылях и убытках">
                <PlReportWidget {...props} />
            </ErrorBoundary>
        </StrictMode>,
    );
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}

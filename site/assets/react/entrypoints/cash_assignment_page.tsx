import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { AssignmentQueueWidget } from '@/react/modules/cash/features/assignment-queue/AssignmentQueueWidget';
import type { AssignmentPageProps } from '@/react/modules/cash/features/assignment-queue/queue.types';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

/** Остров `cash-assignment` на странице «Разнести операции» (templates/transaction/assign.html.twig). Только монтирование. */
function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="cash-assignment"]');
    const raw = element?.dataset.props;
    if (!element || raw === undefined || element.dataset.mounted === '1') {
        return;
    }
    element.dataset.mounted = '1';
    const props = JSON.parse(raw) as AssignmentPageProps;

    createRoot(element).render(
        <StrictMode>
            <ErrorBoundary widgetName="Разнести операции">
                <AssignmentQueueWidget {...props} />
            </ErrorBoundary>
        </StrictMode>,
    );
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}

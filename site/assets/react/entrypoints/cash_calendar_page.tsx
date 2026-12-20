import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { CalendarWidget } from '@/react/modules/cash/features/payment-calendar/CalendarWidget';
import type { CalendarProps } from '@/react/modules/cash/features/payment-calendar/calendar';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="cash-calendar"]');
    const raw = element?.dataset.props;
    if (!element || raw === undefined || element.dataset.mounted === '1') {
        return;
    }
    element.dataset.mounted = '1';
    const props = JSON.parse(raw) as CalendarProps;

    createRoot(element).render(
        <StrictMode>
            <ErrorBoundary widgetName="Платёжный календарь">
                <CalendarWidget {...props} />
            </ErrorBoundary>
        </StrictMode>,
    );
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}

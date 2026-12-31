import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { JournalWidget } from '@/react/modules/balance/features/journal/JournalWidget';
import type { JournalPageProps } from '@/react/modules/balance/features/journal/journal.types';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

/** Остров `balance-journal` на странице «Документы баланса» (templates/balance/journal.html.twig). Только монтирование. */
function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="balance-journal"]');
    const raw = element?.dataset.props;
    if (!element || raw === undefined || element.dataset.mounted === '1') {
        return;
    }
    element.dataset.mounted = '1';
    const props = JSON.parse(raw) as JournalPageProps;

    createRoot(element).render(
        <StrictMode>
            <ErrorBoundary widgetName="Документы баланса">
                <JournalWidget {...props} noticeSlot={document.querySelector<HTMLElement>('[data-journal-notice]')} />
            </ErrorBoundary>
        </StrictMode>,
    );
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}

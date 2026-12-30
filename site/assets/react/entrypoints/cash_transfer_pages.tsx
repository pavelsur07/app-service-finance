import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { TransferPages } from '@/react/modules/cash/features/transfer/TransferPages';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

/** Остров `cash-transfer-pages` — переводы между счетами: страница — `data-page`, пропсы — `data-props`. Только монтирование. */
function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="cash-transfer-pages"]');
    const raw = element?.dataset.props;
    const page = element?.dataset.page;
    if (!element || raw === undefined || page === undefined || element.dataset.mounted === '1') {
        return;
    }
    element.dataset.mounted = '1';

    createRoot(element).render(
        <StrictMode>
            <ErrorBoundary widgetName="Перевод между счетами">
                <TransferPages page={page} props={JSON.parse(raw)} />
            </ErrorBoundary>
        </StrictMode>,
    );
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}

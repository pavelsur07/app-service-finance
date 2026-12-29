import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { OperationsPages } from '@/react/modules/cash/features/operations-pages/OperationsPages';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

/** Остров `cash-operations-pages`: вкладки «История», «Удалённые» и «Авто-правило применено»: страница — `data-page`, пропсы — `data-props`. Только монтирование. */
function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="cash-operations-pages"]');
    const raw = element?.dataset.props;
    const page = element?.dataset.page;
    if (!element || raw === undefined || page === undefined || element.dataset.mounted === '1') {
        return;
    }
    element.dataset.mounted = '1';

    createRoot(element).render(
        <StrictMode>
            <ErrorBoundary widgetName="Операции ДДС">
                <OperationsPages page={page} props={JSON.parse(raw)} />
            </ErrorBoundary>
        </StrictMode>,
    );
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}

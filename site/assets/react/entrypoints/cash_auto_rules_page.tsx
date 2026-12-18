import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { AutoRulesPage } from '@/react/modules/cash/features/auto-rules/AutoRulesPage';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

/** Остров `cash-auto-rules` раздела «Автоправила ДДС»: страница — `data-page`, пропсы — `data-props`. Только монтирование. */
function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="cash-auto-rules"]');
    const raw = element?.dataset.props;
    const page = element?.dataset.page;
    if (!element || raw === undefined || page === undefined || element.dataset.mounted === '1') {
        return;
    }
    element.dataset.mounted = '1';

    createRoot(element).render(
        <StrictMode>
            <ErrorBoundary widgetName="Автоправила ДДС">
                <AutoRulesPage page={page} props={JSON.parse(raw)} />
            </ErrorBoundary>
        </StrictMode>,
    );
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}

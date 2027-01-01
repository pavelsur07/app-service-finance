import { StrictMode, type ReactNode } from 'react';
import { createRoot } from 'react-dom/client';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

/** Стандартный остров Twig с data-props. null сохраняет серверную разметку. */
export function mountIsland<Props>(
    name: string,
    title: string,
    widget: (props: Props, page: string | undefined) => ReactNode,
): void {
    function mount(): void {
        const element = document.querySelector<HTMLElement>(`[data-island="${name}"]`);
        if (!element || element.dataset.mounted === '1' || element.dataset.props === undefined) return;

        let props: Props;
        try {
            props = JSON.parse(element.dataset.props) as Props;
            if (props === null || typeof props !== 'object') throw new TypeError();
        } catch {
            element.dataset.mounted = '1';
            createRoot(element).render(
                <div className="alert alert-danger" role="alert">
                    Не удалось открыть «{title}». Обновите страницу.
                </div>,
            );
            return;
        }

        const content = widget(props, element.dataset.page);
        if (content === null) return;

        element.dataset.mounted = '1';
        createRoot(element).render(
            <StrictMode>
                <ErrorBoundary widgetName={title}>{content}</ErrorBoundary>
            </StrictMode>,
        );
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', mount, { once: true });
    } else {
        mount();
    }
}

import '@/styles/components/sticky-table.css';
import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { DocumentsWidget } from '@/react/modules/finance/features/documents-list/DocumentsWidget';
import type { DocumentsPageProps } from '@/react/modules/finance/features/documents-list/documents.types';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';

function mount(): void {
    const element = document.querySelector<HTMLElement>('[data-island="finance-documents"]');
    const raw = element?.dataset.props;
    if (!element || raw === undefined || element.dataset.mounted === '1') return;
    element.dataset.mounted = '1';
    const props = JSON.parse(raw) as DocumentsPageProps;
    createRoot(element).render(<StrictMode><ErrorBoundary widgetName="Документы ОПиУ"><DocumentsWidget {...props} /></ErrorBoundary></StrictMode>);
}

if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', mount);
else mount();

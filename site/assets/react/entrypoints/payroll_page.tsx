import { createRoot } from 'react-dom/client';
import { ErrorBoundary } from '@/react/shared/ui/ErrorBoundary';
import { PayrollWidget } from '@/react/modules/payroll/features/payroll/PayrollWidget';
import type { PayrollProps } from '@/react/modules/payroll/features/payroll/payroll.types';

const element = document.querySelector<HTMLElement>('[data-island="payroll"]');
if (element?.dataset.props && !element.dataset.mounted) {
    element.dataset.mounted = '1';
    const props = JSON.parse(element.dataset.props) as PayrollProps;
    createRoot(element).render(<ErrorBoundary widgetName="Заработная плата"><PayrollWidget {...props} /></ErrorBoundary>);
}

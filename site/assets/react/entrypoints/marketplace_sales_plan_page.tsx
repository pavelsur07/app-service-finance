import { PlanWidget } from '@/react/modules/marketplace-sales-plan/features/plan/PlanWidget';
import type { PlanPageProps } from '@/react/modules/marketplace-sales-plan/features/plan/plan.types';
import { ReportWidget } from '@/react/modules/marketplace-sales-plan/features/report/ReportWidget';
import type { ReportPageProps } from '@/react/modules/marketplace-sales-plan/features/report/report.types';
import { mountIsland } from '@/react/shared/lib/mountIsland';
import '@/styles/pages/marketplace-economics.css';

/** Острова «План-Факт продаж» (templates/marketplace_sales_plan/index.html.twig): на странице — один. Только монтирование. */
mountIsland<ReportPageProps>('marketplace-sales-plan-report', 'План-Факт продаж', (props) => <ReportWidget {...props} />);
mountIsland<PlanPageProps>('marketplace-sales-plan-plan', 'План-Факт продаж', (props) => <PlanWidget {...props} />);

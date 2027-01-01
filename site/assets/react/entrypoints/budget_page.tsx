import '../../styles/pages/report-screen.css';
import '../../styles/pages/report-table.css';
import '../../styles/pages/budget-report.css';
import { BudgetGridWidget } from '@/react/modules/budget/features/budget-grid/BudgetGridWidget';
import { PlanFactWidget } from '@/react/modules/budget/features/plan-fact/PlanFactWidget';
import type { PlanFactPageProps } from '@/react/modules/budget/features/plan-fact/plan-fact.types';
import { VersionsWidget } from '@/react/modules/budget/features/versions/VersionsWidget';
import type { VersionsPageProps, VersionPageProps } from '@/react/modules/budget/shared/budget-page.types';
import { mountIsland } from '@/react/shared/lib/mountIsland';

mountIsland<VersionsPageProps | VersionPageProps | PlanFactPageProps>('budget-page', 'Бюджет ОПиУ', (props) => (
    <>
        {props.page === 'versions' && <VersionsWidget {...props} />}
        {props.page === 'version' && <BudgetGridWidget {...props} />}
        {props.page === 'plan-fact' && <PlanFactWidget {...props} />}
    </>
));

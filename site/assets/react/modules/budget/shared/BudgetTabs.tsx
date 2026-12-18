import { BUDGET_PLAN_FACT, yearUrl } from './budget-routes';

interface BudgetTabsProps {
    year: number;
    active: 'versions' | 'plan-fact';
    count?: number;
}

export function BudgetTabs({ year, active, count }: BudgetTabsProps): JSX.Element {
    return (
        <div className="card-header">
            <ul className="nav nav-tabs card-header-tabs">
                <li className="nav-item">
                    <a
                        className={`nav-link${active === 'versions' ? ' active' : ''}`}
                        href={yearUrl(year)}
                        aria-current={active === 'versions' ? 'page' : undefined}
                    >
                        Варианты{count !== undefined && <span className="cnt">{count}</span>}
                    </a>
                </li>
                <li className="nav-item">
                    <a
                        className={`nav-link${active === 'plan-fact' ? ' active' : ''}`}
                        href={`${BUDGET_PLAN_FACT}?year=${year}`}
                        aria-current={active === 'plan-fact' ? 'page' : undefined}
                    >
                        План–факт
                    </a>
                </li>
            </ul>
        </div>
    );
}

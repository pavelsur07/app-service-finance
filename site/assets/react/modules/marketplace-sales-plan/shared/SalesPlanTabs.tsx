import type { SalesPlanPageProps } from './types';

export interface SalesPlanTabsProps {
    pages: SalesPlanPageProps['pages'];
    active: 'report' | 'plan';
}

/** Вкладки раздела — отдельные страницы, как у «Операций ДДС». */
export function SalesPlanTabs({ pages, active }: SalesPlanTabsProps): JSX.Element {
    const tabs = [{ id: 'report', label: 'РнП', href: pages.report }, { id: 'plan', label: 'План', href: pages.plan }];

    return (
        <div className="card-header">
            <ul className="nav nav-tabs card-header-tabs">
                {tabs.map((tab) => (
                    <li key={tab.id} className="nav-item">
                        <a className={tab.id === active ? 'nav-link active' : 'nav-link'} href={tab.href} aria-current={tab.id === active ? 'page' : undefined}>{tab.label}</a>
                    </li>
                ))}
            </ul>
        </div>
    );
}

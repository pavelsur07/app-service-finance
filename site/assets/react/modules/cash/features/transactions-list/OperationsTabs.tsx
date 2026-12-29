import { ROUTES } from './transactions.api';

const TABS = [
    { id: 'all', label: 'Все', href: ROUTES.index },
    { id: 'audit', label: 'История', href: ROUTES.audit },
    { id: 'deleted', label: 'Удалённые', href: ROUTES.deleted },
    { id: 'auto-rule-apply', label: 'Авто-правило применено', href: ROUTES.autoRuleApply },
    { id: 'review', label: 'Проверка', href: ROUTES.review },
] as const;

export type OperationsTab = (typeof TABS)[number]['id'];

/** Вкладки раздела «Операции ДДС» — как `transaction/_tabs.html.twig` на странице «Проверка». */
export function OperationsTabs({ active }: { active: OperationsTab }): JSX.Element {
    return (
        <div className="card-header">
            <ul className="nav nav-tabs card-header-tabs">
                {TABS.map((tab) => (
                    <li key={tab.id} className="nav-item">
                        <a className={tab.id === active ? 'nav-link active' : 'nav-link'} href={tab.href} aria-current={tab.id === active ? 'page' : undefined}>{tab.label}</a>
                    </li>
                ))}
            </ul>
        </div>
    );
}

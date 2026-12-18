import { MerchantAliasesWidget } from './aliases/MerchantAliasesWidget';
import { CandidatesWidget } from './candidates/CandidatesWidget';
import { CheckWidget } from './check/CheckWidget';
import { RuleFormWidget } from './form/RuleFormWidget';
import { AutoRulesListWidget } from './list/AutoRulesListWidget';
import { CompanyQualityPage } from './quality/CompanyQualityPage';
import { CoverageOperationsPage } from './quality/CoverageOperationsPage';
import { RuleQualityPage } from './quality/RuleQualityPage';
import type { AliasesPageProps, AutoRulesPageName, CandidatesPageProps, CheckPageProps, CoveragePageProps, FormPageProps, ListPageProps, QualityPageProps } from './types';

export interface AutoRulesPageProps {
    /** `data-page` оболочки. */
    page: AutoRulesPageName | string;
    /** `data-props` — тип по странице, см. `types.ts`. */
    props: unknown;
}

/** Страница раздела по `data-page`. */
export function AutoRulesPage({ page, props }: AutoRulesPageProps): JSX.Element | null {
    switch (page) {
        case 'list':
            return <AutoRulesListWidget {...(props as ListPageProps)} />;
        case 'check':
            return <CheckWidget {...(props as CheckPageProps)} />;
        case 'quality':
            return <RuleQualityPage {...(props as QualityPageProps)} />;
        case 'company-quality':
            // Пропсы (CompanyQualityPageProps) странице не нужны: период — в адресе, кнопок изменения нет.
            return <CompanyQualityPage />;
        case 'coverage':
            return <CoverageOperationsPage {...(props as CoveragePageProps)} />;
        case 'candidates':
            return <CandidatesWidget {...(props as CandidatesPageProps)} />;
        case 'aliases':
            return <MerchantAliasesWidget {...(props as AliasesPageProps)} />;
        case 'form':
            return <RuleFormWidget {...(props as FormPageProps)} />;
        default:
            return null;
    }
}

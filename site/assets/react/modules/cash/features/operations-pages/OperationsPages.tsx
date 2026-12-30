import { AuditPage } from './AuditPage';
import { AutoRuleApplyPage } from './AutoRuleApplyPage';
import { DeletedPage } from './DeletedPage';
import { ReviewPage } from '../category-review/ReviewPage';
import type { AutoRuleApplyPageProps, BasePageProps, ReviewPageProps } from './types';

export interface OperationsPagesProps {
    /** `data-page` оболочки. */
    page: string;
    /** `data-props` — тип по странице, см. `types.ts`. */
    props: unknown;
}

/** Вкладка раздела «Операции ДДС» по `data-page`. */
export function OperationsPages({ page, props }: OperationsPagesProps): JSX.Element | null {
    switch (page) {
        case 'audit':
            return <AuditPage />;
        case 'deleted':
            return <DeletedPage {...(props as BasePageProps)} />;
        case 'auto-rule-apply':
            return <AutoRuleApplyPage {...(props as AutoRuleApplyPageProps)} />;
        case 'review':
            return <ReviewPage {...(props as ReviewPageProps)} />;
        default:
            return null;
    }
}

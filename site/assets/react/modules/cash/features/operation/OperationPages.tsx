import { EditPage, NewPage } from './EditorPages';
import { RefundPlPage } from './RefundPlPage';
import { ShowPage } from './ShowPage';
import { SplitsPage } from './SplitsPage';
import type { OperationPageProps, PageProps } from './types';

export interface OperationPagesProps {
    /** `data-page` оболочки. */
    page: string;
    /** `data-props` — тип по странице, см. `types.ts`. */
    props: unknown;
}

/** Страница операции ДДС по `data-page`. */
export function OperationPages({ page, props }: OperationPagesProps): JSX.Element | null {
    switch (page) {
        case 'new':
            return <NewPage {...(props as PageProps)} />;
        case 'edit':
            return <EditPage {...(props as OperationPageProps)} />;
        case 'show':
            return <ShowPage {...(props as OperationPageProps)} />;
        case 'splits':
            return <SplitsPage {...(props as OperationPageProps)} />;
        case 'refund-pl':
            return <RefundPlPage {...(props as OperationPageProps)} />;
        default:
            return null;
    }
}

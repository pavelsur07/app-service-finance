import type { OperationPageProps, PageProps } from '../operation/types';
import { DeletedPage } from './DeletedPage';
import { EditPage, NewPage } from './EditorPages';
import { ShowPage } from './ShowPage';

export interface TransferPagesProps {
    /** `data-page` оболочки. */
    page: string;
    /** `data-props` — тип по странице. */
    props: unknown;
}

/** Страница перевода между счетами по `data-page`. */
export function TransferPages({ page, props }: TransferPagesProps): JSX.Element | null {
    switch (page) {
        case 'new':
            return <NewPage {...(props as PageProps)} />;
        case 'edit':
            return <EditPage {...(props as OperationPageProps)} />;
        case 'show':
            return <ShowPage {...(props as OperationPageProps)} />;
        case 'deleted':
            return <DeletedPage {...(props as PageProps)} />;
        default:
            return null;
    }
}

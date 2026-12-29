import { CopyPage, EditPage, NewPage } from './EditorPages';
import type { SavedDocumentPageProps } from './EditorPages';
import { ShowPage } from './ShowPage';

const PAGES: Readonly<Record<string, (props: SavedDocumentPageProps) => JSX.Element>> = { new: NewPage, copy: CopyPage, edit: EditPage, show: ShowPage };

export interface DocumentPagesProps {
    page: string;
    props: SavedDocumentPageProps;
}

/** Страницы одного документа ОПиУ: какая — решает сервер. */
export function DocumentPages({ page, props }: DocumentPagesProps): JSX.Element {
    const Page = PAGES[page];
    if (Page === undefined) {
        throw new Error(`Неизвестная страница документа «${page}»`);
    }

    return <Page {...props} />;
}

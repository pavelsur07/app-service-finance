import type { SavedDocumentPageProps } from '@/react/modules/finance/features/document/EditorPages';
import { DocumentPages } from '@/react/modules/finance/features/document/DocumentPages';
import { mountIsland } from '@/react/shared/lib/mountIsland';

/** Остров `finance-document` — страницы одного документа ОПиУ: страница — `data-page`, пропсы — `data-props`. Только монтирование. */
mountIsland<SavedDocumentPageProps>('finance-document', 'Документ ОПиУ', (props, page) => (
    page === undefined ? null : <DocumentPages page={page} props={props} />
));

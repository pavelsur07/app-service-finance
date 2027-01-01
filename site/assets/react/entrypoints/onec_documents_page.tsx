import { DocumentsWidget } from '@/react/modules/onec/features/documents/DocumentsWidget';
import type { DocumentsPageProps } from '@/react/modules/onec/features/documents/documents.types';
import { mountIsland } from '@/react/shared/lib/mountIsland';

/** Остров `onec-documents` на странице «Документы 1С» (templates/onec/data.html.twig). Только монтирование. */
mountIsland<DocumentsPageProps>('onec-documents', 'Документы 1С', (props) => (
    <DocumentsWidget {...props} />
));

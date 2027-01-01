import '@/styles/components/sticky-table.css';
import { DocumentsWidget } from '@/react/modules/finance/features/documents-list/DocumentsWidget';
import type { DocumentsPageProps } from '@/react/modules/finance/features/documents-list/documents.types';
import { mountIsland } from '@/react/shared/lib/mountIsland';

mountIsland<DocumentsPageProps>('finance-documents', 'Документы ОПиУ', (props) => (
    <DocumentsWidget {...props} />
));

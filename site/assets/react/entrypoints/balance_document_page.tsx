import { DocumentPage } from '@/react/modules/balance/features/document/DocumentPage';
import type { DocumentPageProps } from '@/react/modules/balance/features/document/document.types';
import { mountIsland } from '@/react/shared/lib/mountIsland';

/** Остров `balance-document` на странице «Документ баланса» (templates/balance/document.html.twig). Только монтирование. */
mountIsland<DocumentPageProps>('balance-document', 'Документ баланса', (props) => (
    <DocumentPage {...props} />
));

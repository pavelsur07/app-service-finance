import './document.css';
import type { DocumentPageProps } from './document.types';
import { DocumentEditor } from './DocumentEditor';
import { DocumentView } from './DocumentView';

/** Документ баланса: форма черновика при праве подготовки, иначе просмотр. */
export function DocumentPage(props: DocumentPageProps): JSX.Element {
    const { document, permissions } = props;

    return document !== null && (document.status === 'posted' || !permissions.prepare)
        ? <DocumentView props={props} document={document} />
        : <DocumentEditor props={props} />;
}

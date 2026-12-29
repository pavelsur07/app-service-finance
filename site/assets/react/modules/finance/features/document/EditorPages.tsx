import { useResource } from '@/react/shared/lib/useResource';
import { BlockSkeleton, LoadState } from '@/react/shared/ui/LoadState';
import { API_URLS, ROUTES } from './document.api';
import type { Card, FormOptions } from './document.api';
import { DocumentEditor } from './DocumentEditor';
import type { DocumentPageProps } from './DocumentEditor';

export interface SavedDocumentPageProps extends DocumentPageProps {
    id: string;
}

const LIST = { href: ROUTES.list, label: 'К списку документов' };
const skeleton = <BlockSkeleton label="Загружаю документ" lines={8} />;

/** «Новый документ ОПиУ». */
export function NewPage(props: DocumentPageProps): JSX.Element {
    const options = useResource<FormOptions>(API_URLS.form);

    return (
        <LoadState resource={options} resetHref={ROUTES.create} notFound={LIST} skeleton={skeleton}>
            {(data) => <DocumentEditor {...props} mode="new" card={null} options={data} onReload={options.reload} />}
        </LoadState>
    );
}

/** Копия: возврат и валютный документ без курса не копируются — отказ сервера и ссылка на документ. */
export function CopyPage({ id, ...props }: SavedDocumentPageProps): JSX.Element {
    return <SavedPage {...props} mode="copy" id={id} url={API_URLS.copy(id)} />;
}

/** Правка документа; без права записи — только чтение. */
export function EditPage({ id, ...props }: SavedDocumentPageProps): JSX.Element {
    return <SavedPage {...props} mode="edit" id={id} url={API_URLS.card(id)} />;
}

function SavedPage({ mode, id, url, ...props }: SavedDocumentPageProps & { mode: 'copy' | 'edit'; url: string }): JSX.Element {
    const options = useResource<FormOptions>(API_URLS.form);
    const card = useResource<Card>(url);
    const back = { resetHref: ROUTES.show(id), resetLabel: 'К документу', notFound: LIST, skeleton };

    return (
        <LoadState resource={card} {...back}>
            {(document) => (
                <LoadState resource={options} {...back}>
                    {/* Документ, открытый заново после конфликта, — новая форма. */}
                    {(data) => <DocumentEditor key={document.version} {...props} mode={mode} card={document} sourceId={mode === 'copy' ? id : undefined} options={data} onReload={card.reload} />}
                </LoadState>
            )}
        </LoadState>
    );
}

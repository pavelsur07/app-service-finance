import { useResource } from '@/react/shared/lib/useResource';
import { BlockSkeleton, LoadState } from '../auto-rules/common/LoadState';
import { ROUTES } from '../transactions-list/transactions.api';
import { API_URLS } from './operation.api';
import type { Card, FormOptions } from './operation.api';
import { OperationEditor } from './OperationEditor';
import type { OperationPageProps, PageProps } from './types';

const LIST = { href: ROUTES.index, label: 'К списку операций' };
const skeleton = <BlockSkeleton label="Загружаю операцию" lines={8} />;

/** «Новая операция ДДС». */
export function NewPage(props: PageProps): JSX.Element {
    const options = useResource<FormOptions>(API_URLS.form);

    return (
        <LoadState resource={options} resetHref={ROUTES.newTransaction} notFound={LIST} skeleton={skeleton}>
            {(data) => <OperationEditor {...props} card={null} options={data} onReload={options.reload} />}
        </LoadState>
    );
}

/** Правка операции; удалённая и без права записи — только чтение. */
export function EditPage({ id, ...props }: OperationPageProps): JSX.Element {
    const options = useResource<FormOptions>(API_URLS.form);
    const card = useResource<Card>(API_URLS.card(id));

    return (
        <LoadState resource={card} resetHref={ROUTES.edit(id)} notFound={LIST} skeleton={skeleton}>
            {(operation) => (
                <LoadState resource={options} resetHref={ROUTES.edit(id)} notFound={LIST} skeleton={skeleton}>
                    {/* Восстановленная операция — новая форма: прежняя была только для чтения. */}
                    {(data) => <OperationEditor key={operation.deleted_at ?? ''} {...props} card={operation} options={data} onReload={card.reload} />}
                </LoadState>
            )}
        </LoadState>
    );
}

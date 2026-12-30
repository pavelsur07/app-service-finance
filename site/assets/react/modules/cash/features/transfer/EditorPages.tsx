import { useResource } from '@/react/shared/lib/useResource';
import { BlockSkeleton, LoadState } from '../auto-rules/common/LoadState';
import type { OperationPageProps, PageProps } from '../operation/types';
import { ROUTES } from '../transactions-list/transactions.api';
import { API_URLS, editHref } from './transfer.api';
import type { Card, FormOptions } from './transfer.api';
import { TransferEditor } from './TransferEditor';

export const LIST = { href: ROUTES.index, label: 'К операциям ДДС' };
export const skeleton = <BlockSkeleton label="Загружаю перевод" lines={8} />;

export function NewPage(props: PageProps): JSX.Element {
    const options = useResource<FormOptions>(API_URLS.form);

    return (
        <LoadState resource={options} resetHref={ROUTES.newTransfer} notFound={LIST} skeleton={skeleton}>
            {(data) => <TransferEditor {...props} card={null} options={data} onReload={options.reload} />}
        </LoadState>
    );
}

export function EditPage({ id, ...props }: OperationPageProps): JSX.Element {
    const options = useResource<FormOptions>(API_URLS.form);
    const card = useResource<Card>(API_URLS.card(id));

    return (
        <LoadState resource={card} resetHref={editHref(id)} notFound={LIST} skeleton={skeleton}>
            {(transfer) => (
                <LoadState resource={options} resetHref={editHref(id)} notFound={LIST} skeleton={skeleton}>
                    {/* Счета перечитываются вместе с переводом: его могли перенести на новый счёт. Перечитанный после чужой правки перевод — новая форма. */}
                    {(data) => <TransferEditor key={transfer.version} {...props} card={transfer} options={data} onReload={() => { options.reload(); card.reload(); }} />}
                </LoadState>
            )}
        </LoadState>
    );
}

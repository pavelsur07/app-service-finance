import { useResource } from '@/react/shared/lib/useResource';
import { BlockSkeleton, LoadState } from '@/react/shared/ui/LoadState';
import { cardUrl, ROUTES } from './counterparties.api';
import type { CounterpartiesPageProps, CounterpartyRow } from './counterparties.types';
import { CounterpartyEditor } from './CounterpartyEditor';
import { ListPage } from './ListPage';
import { NormalizePage } from './NormalizePage';

function EditPage({ id, ...props }: CounterpartiesPageProps & { id: string }): JSX.Element {
    const card = useResource<CounterpartyRow>(cardUrl(id));

    return (
        <LoadState resource={card} resetHref={ROUTES.edit(id)} notFound={{ href: ROUTES.index, label: 'К контрагентам' }} skeleton={<BlockSkeleton label="Загружаю контрагента" lines={8} />}>
            {(data) => <CounterpartyEditor {...props} card={data} />}
        </LoadState>
    );
}

/** Страница раздела «Контрагенты» по `data-page` оболочки. */
export function CounterpartyPages({ page, props }: { page: string; props: CounterpartiesPageProps }): JSX.Element | null {
    switch (page) {
        case 'index':
            return <ListPage {...props} />;
        case 'new':
            return <CounterpartyEditor {...props} card={null} />;
        case 'edit':
            return props.id === null ? null : <EditPage {...props} id={props.id} />;
        case 'normalize':
            return <NormalizePage {...props} />;
        default:
            return null;
    }
}

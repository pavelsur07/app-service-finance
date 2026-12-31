import { useEffect, useRef } from 'react';
import { useResource } from '@/react/shared/lib/useResource';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import { LoadState } from '@/react/shared/ui/LoadState';
import { TableSkeleton } from '@/react/shared/ui/Skeleton';
import { query } from '../common/query';
import type { Card, CardPageProps, CardUrl } from './card.types';
import { apiUrl, NO_FILTERS, readAccountUrl, readArticleUrl, toSearch } from './cardUrl';
import { CardView } from './CardView';

/** Карточка счёта или статьи: период, вид, отбор и страница — в адресе. */
export function CardWidget(props: CardPageProps): JSX.Element {
    const { kind, id } = props;
    const { state: url, navigate, hrefFor } = useUrlState<CardUrl>(kind === 'accounts' ? readAccountUrl : readArticleUrl, toSearch);
    const address = apiUrl(props, url);
    const resource = useResource<Card>(address);
    const rootRef = useRef<HTMLDivElement>(null);
    const { data, dataUrl, loading } = resource;
    const current = !loading && dataUrl === address ? data : null;

    useEffect(() => {
        if (current === null) {
            return;
        }
        // Ссылка на статью в шапке ведёт на тот же период.
        const article = document.querySelector<HTMLAnchorElement>('[data-card-article]');
        if (article) {
            article.search = query({ from: current.from, to: current.to });
        }
        // Страница за концом списка: сервер вернул последнюю — адрес показывает её же.
        if (current.page !== url.page) {
            navigate({ ...url, page: current.page }, true);
        }
    }, [current, url, navigate]);

    const go = (next: Partial<CardUrl>): void => navigate({ ...url, page: 1, ...next });
    const reset = `/balance/${kind}/${encodeURIComponent(id)}/card`;

    return (
        <div ref={rootRef}>
            <LoadState
                resource={resource}
                inCard
                resetHref={reset}
                resetLabel="Показать этот месяц"
                notFound={{ href: reset, label: 'Сбросить фильтры' }}
                skeleton={<TableSkeleton label="Загружаю движения" columns={['Дата', 'Документ', 'Изменение', 'Остаток после']} />}
            >
                {(card) => (
                    <CardView
                        kind={kind}
                        card={card}
                        url={url}
                        onPeriod={({ from, to }) => go({ from, to })}
                        onView={(view) => navigate({ ...url, view })}
                        onFilters={(next) => go({ filters: { ...url.filters, ...next } })}
                        onReset={() => go({ filters: NO_FILTERS })}
                        pageHref={(page) => hrefFor({ ...url, page })}
                        onPage={(page) => {
                            go({ page });
                            rootRef.current?.scrollIntoView({ block: 'start' });
                        }}
                    />
                )}
            </LoadState>
        </div>
    );
}

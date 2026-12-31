import { useEffect } from 'react';
import { createPortal } from 'react-dom';
import { useOpenBranches } from '@/react/shared/category-tree/useOpenBranches';
import { useResource } from '@/react/shared/lib/useResource';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import { LoadState } from '@/react/shared/ui/LoadState';
import { TableSkeleton } from '@/react/shared/ui/Skeleton';
import type { Movements, MovementsPageProps, MovementsUrl } from './movements.types';
import { MOVEMENTS_PAGE, movementsUrl, readUrl, reportTab, toSearch } from './movementsUrl';
import { MovementsView } from './MovementsView';

export interface MovementsWidgetProps extends MovementsPageProps {
    /** Место серверной страницы для подзаголовка. */
    leadSlot: HTMLElement | null;
}

/** Экран «Движения»: период, поиск и показ всех счетов — в адресе, свёрнутые группы — в браузере. */
export function MovementsWidget({ companyId, leadSlot }: MovementsWidgetProps): JSX.Element {
    const { state: url, navigate } = useUrlState<MovementsUrl>(readUrl, toSearch);
    const resource = useResource<Movements>(movementsUrl(url));
    const branches = useOpenBranches(`vf.balance-movements.closed.${companyId}`);
    const { data, dataUrl } = resource;
    const current = data !== null && dataUrl === movementsUrl(url) ? data : null;

    // Вкладки серверной страницы идут за периодом.
    useEffect(() => {
        const nav = document.querySelector('[data-balance-nav]');
        const active = nav?.querySelector<HTMLAnchorElement>('[aria-current="page"]');
        const report = [...nav?.querySelectorAll('a') ?? []].find((link) => link.pathname === '/balance/');
        if (active) {
            active.search = toSearch(url);
        }
        if (report && current !== null) {
            report.search = reportTab(current);
        }
    }, [current, url]);

    return (
        <>
            {leadSlot !== null && data !== null && createPortal(data.initialized ? 'Остатки счетов на начало и конец периода и всё, что изменилось между ними.' : 'Как изменились остатки счетов за период.', leadSlot)}
            <LoadState
                resource={resource}
                inCard
                resetHref={MOVEMENTS_PAGE}
                resetLabel="Показать этот месяц"
                notFound={{ href: MOVEMENTS_PAGE, label: 'Обновить страницу' }}
                skeleton={<TableSkeleton label="Загружаю движения" columns={['Счёт', 'На начало', 'Увеличение', 'Уменьшение', 'На конец']} />}
            >
                {(movements) => (
                    <MovementsView
                        movements={movements}
                        url={url}
                        closed={branches.ids ?? []}
                        onClosed={branches.set}
                        onPeriod={({ from, to }) => navigate({ ...url, from, to })}
                        onSearch={(q) => navigate({ ...url, q }, true)}
                        onAll={(all) => navigate({ ...url, all })}
                    />
                )}
            </LoadState>
        </>
    );
}

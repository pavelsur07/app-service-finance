import type { ReactNode } from 'react';
import { navClick } from '@/react/shared/lib/navClick';
import type { SortDir } from './sort';

export interface SortLinkProps {
    /** Таблица отсортирована по этой колонке. */
    active: boolean;
    /** Текущее направление — для шеврона активной колонки. */
    dir: SortDir;
    /** Адрес с сортировкой после клика: ссылка работает и в новой вкладке. */
    href: string;
    onSort: () => void;
    children: ReactNode;
}

/**
 * Заголовок колонки с сортировкой: ссылка и шеврон направления у активной колонки
 * (как в «Unit — Экономика»). `aria-sort` ставит `<th>` — см. `ariaSort`.
 */
export function SortLink({ active, dir, href, onSort, children }: SortLinkProps): JSX.Element {
    return (
        <a href={href} onClick={navClick(onSort)}>
            {children}
            {active && <i className={`ti ti-chevron-${dir === 'asc' ? 'up' : 'down'} ms-1`} aria-hidden="true" />}
        </a>
    );
}

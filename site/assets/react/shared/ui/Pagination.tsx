import { formatDecimal } from '@/react/shared/format/amount';
import { navClick } from '@/react/shared/lib/navClick';
import { pageWindow, totalPages } from './pagination';

export interface PaginationProps {
    page: number;
    perPage: number;
    total: number;
    /** Адрес страницы — ссылки работают и с колёсиком/в новой вкладке. */
    hrefFor: (page: number) => string;
    onPage: (page: number) => void;
}

const num = (n: number): string => formatDecimal(String(n), 0);

/** Пагинация как `partials/_pagination.html.twig`: «Показано с … по … из …» и номера страниц. */
export function Pagination({ page, perPage, total, hrefFor, onPage }: PaginationProps): JSX.Element | null {
    if (total <= 0) {
        return null;
    }
    const pages = totalPages(total, perPage);
    const current = Math.min(Math.max(1, page), pages);
    const link = (target: number, label: JSX.Element | number, aria?: string): JSX.Element => (
        <a
            className="page-link"
            href={hrefFor(target)}
            aria-label={aria}
            onClick={navClick(() => onPage(target))}
        >
            {label}
        </a>
    );
    const arrow = (target: number, enabled: boolean, icon: string, aria: string): JSX.Element => (
        <li className={enabled ? 'page-item' : 'page-item disabled'}>
            {enabled
                ? link(target, <i className={`ti ${icon}`} aria-hidden="true" />, aria)
                : <span className="page-link" aria-disabled="true" aria-label={aria}><i className={`ti ${icon}`} aria-hidden="true" /></span>}
        </li>
    );

    return (
        <div className="d-flex flex-wrap align-items-center gap-2 w-100">
            <p className="m-0 text-secondary vf-pager-caption">
                Показано с {num((current - 1) * perPage + 1)} по {num(Math.min(current * perPage, total))} из {num(total)}
            </p>
            {pages > 1 && (
                <nav className="ms-auto" aria-label="Пагинация">
                    <ul className="pagination m-0 flex-wrap">
                        {arrow(current - 1, current > 1, 'ti-chevron-left', 'Назад')}
                        {pageWindow(current, pages).map((item, i) => item === '…' ? (
                            <li key={`gap-${i}`} className="page-item disabled"><span className="page-link">…</span></li>
                        ) : item === current ? (
                            <li key={item} className="page-item active"><span className="page-link" aria-current="page">{item}</span></li>
                        ) : (
                            <li key={item} className="page-item">{link(item, item)}</li>
                        ))}
                        {arrow(current + 1, current < pages, 'ti-chevron-right', 'Вперёд')}
                    </ul>
                </nav>
            )}
        </div>
    );
}

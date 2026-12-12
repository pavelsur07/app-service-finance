export type PageItem = number | '…';

export function totalPages(total: number, perPage: number): number {
    return Math.max(1, Math.ceil(total / perPage));
}

/** Номера страниц как в `partials/_pagination.html.twig`: до 9 — все, дальше окно ±2 с многоточиями. */
export function pageWindow(current: number, total: number): PageItem[] {
    if (total <= 9) {
        return Array.from({ length: total }, (_, i) => i + 1);
    }
    const start = Math.max(2, current - 2);
    const end = Math.min(total - 1, current + 2);
    const pages: PageItem[] = [1];
    if (start > 2) {
        pages.push('…');
    }
    for (let n = start; n <= end; n++) {
        pages.push(n);
    }
    if (end < total - 1) {
        pages.push('…');
    }
    pages.push(total);

    return pages;
}

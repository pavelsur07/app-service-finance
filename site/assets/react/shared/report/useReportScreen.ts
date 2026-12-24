import { useEffect, useLayoutEffect, useState } from 'react';
import { loadSetting, readDensity, saveSetting, scrollStep } from './preferences';

interface ReportScreen {
    compact: boolean;
    fullscreen: boolean;
    narrow: boolean;
    moreRight: boolean;
    toggleDensity: () => void;
    toggleFullscreen: () => void;
    scrollRight: () => void;
}

const DENSITY = 'vf.report.density';
const MOBILE = '(max-width: 767px), (max-height: 540px)';

/** Узкий экран отчёта: фильтры в окне, компактные строки. */
export function useNarrow(query = MOBILE): boolean {
    const [narrow, setNarrow] = useState(() => window.matchMedia(query).matches);
    useEffect(() => {
        const media = window.matchMedia(query);
        const update = (): void => setNarrow(media.matches);
        media.addEventListener('change', update);

        return () => media.removeEventListener('change', update);
    }, [query]);

    return narrow;
}

export function useReportScreen(viewport: HTMLElement, columns?: readonly unknown[]): ReportScreen {
    const narrow = useNarrow();
    const [density, setDensity] = useState(() => loadSetting('localStorage', DENSITY));
    const [fullscreen, setFullscreen] = useState(false);
    const [moreRight, setMoreRight] = useState(false);
    const compact = readDensity(density, narrow);

    useLayoutEffect(() => {
        document.body.classList.toggle('report-compact', compact);

        return () => document.body.classList.remove('report-compact');
    }, [compact]);

    useLayoutEffect(() => {
        if (!fullscreen) return;
        // При увеличении окна браузер сдвигает прокрутку от правого и нижнего края.
        const { scrollLeft, scrollTop } = viewport;
        document.body.classList.add('report-fullscreen');
        const left = viewport.scrollLeft;
        const top = viewport.scrollTop;
        const escape = (event: KeyboardEvent): void => {
            if (event.key === 'Escape' && !event.defaultPrevented) setFullscreen(false);
        };
        window.addEventListener('keydown', escape);

        return () => {
            const x = viewport.scrollLeft === left ? scrollLeft : viewport.scrollLeft;
            const y = viewport.scrollTop === top ? scrollTop : viewport.scrollTop;
            document.body.classList.remove('report-fullscreen');
            viewport.scrollTo(x, y);
            window.removeEventListener('keydown', escape);
        };
    }, [fullscreen, viewport]);

    useLayoutEffect(() => {
        const update = (): void => {
            const more = viewport.scrollLeft + viewport.clientWidth < viewport.scrollWidth - 1;
            viewport.toggleAttribute('data-more-left', viewport.scrollLeft > 1);
            viewport.toggleAttribute('data-more-right', more);
            setMoreRight(more);
            // Разные пороги исключают дрожание при изменении высоты шапки.
            if (viewport.scrollTop > 120) document.body.classList.add('report-scrolled');
            if (viewport.scrollTop < 8) document.body.classList.remove('report-scrolled');
        };
        // Очень крупный итог не должен перекрыть рабочую часть таблицы проектов.
        const total = viewport.querySelector<HTMLElement>('th[data-report-total]');
        const first = viewport.querySelector('th');
        const measure = (): void => {
            if (total && first) {
                viewport.toggleAttribute('data-total-wide', scrollStep(viewport.clientWidth, first.offsetWidth, total.offsetWidth) < 140);
            }
            update();
        };
        const observer = new ResizeObserver(measure);
        if (total && first) {
            observer.observe(total);
            observer.observe(first);
        }
        observer.observe(viewport);
        viewport.querySelectorAll('table').forEach(table => observer.observe(table));
        viewport.addEventListener('scroll', update, { passive: true });
        measure();

        return () => {
            observer.disconnect();
            viewport.removeAttribute('data-total-wide');
            viewport.removeAttribute('data-more-left');
            viewport.removeAttribute('data-more-right');
            viewport.removeEventListener('scroll', update);
            document.body.classList.remove('report-scrolled');
        };
    // В асинхронном отчёте при первом рендере таблицы ещё нет.
    }, [viewport, columns]);

    return {
        compact, fullscreen, narrow, moreRight,
        toggleDensity: () => {
            const next = compact ? 'normal' : 'compact';
            setDensity(next);
            saveSetting('localStorage', DENSITY, next);
        },
        toggleFullscreen: () => setFullscreen(value => !value),
        scrollRight: () => {
            const total = viewport.querySelector<HTMLElement>('th[data-report-total]');
            const pinned = total && getComputedStyle(total).right !== 'auto' ? total.offsetWidth : 0;
            const first = viewport.querySelector('th');
            if (!first) return;
            const edge = first.getBoundingClientRect().right;
            const headers = first.parentElement?.querySelectorAll('th:not(:first-child)') ?? [];
            const starts = Array.from(headers, cell => cell.getBoundingClientRect().left - edge);

            viewport.scrollBy({ left: scrollStep(viewport.clientWidth, first.offsetWidth, pinned, starts) });
        },
    };
}

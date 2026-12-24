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

export function useReportScreen(viewport: HTMLElement, columns?: readonly unknown[]): ReportScreen {
    const [narrow, setNarrow] = useState(() => window.matchMedia(MOBILE).matches);
    const [density, setDensity] = useState(() => loadSetting('localStorage', DENSITY));
    const [fullscreen, setFullscreen] = useState(false);
    const [moreRight, setMoreRight] = useState(false);
    const compact = readDensity(density, narrow);

    useEffect(() => {
        const media = window.matchMedia(MOBILE);
        const update = (): void => setNarrow(media.matches);
        media.addEventListener('change', update);

        return () => media.removeEventListener('change', update);
    }, []);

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
        const observer = new ResizeObserver(update);
        observer.observe(viewport);
        viewport.querySelectorAll('table').forEach(table => observer.observe(table));
        viewport.addEventListener('scroll', update, { passive: true });
        update();

        return () => {
            observer.disconnect();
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
            viewport.scrollBy({ left: scrollStep(viewport.clientWidth, viewport.querySelector('th')?.offsetWidth ?? 0, pinned) });
        },
    };
}

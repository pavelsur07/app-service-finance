import { useEffect, useLayoutEffect, useState } from 'react';
import { loadSetting, readDensity, saveSetting } from './preferences';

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

export function useReportScreen(viewport: HTMLElement): ReportScreen {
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
        const body = document.body;
        body.classList.toggle('report-fullscreen', fullscreen);
        body.classList.toggle('report-compact', compact);
        const escape = (event: KeyboardEvent): void => {
            if (event.key === 'Escape' && !event.defaultPrevented) setFullscreen(false);
        };
        window.addEventListener('keydown', escape);

        return () => {
            body.classList.remove('report-fullscreen', 'report-compact');
            window.removeEventListener('keydown', escape);
        };
    }, [fullscreen, compact]);

    useLayoutEffect(() => {
        const update = (): void => {
            setMoreRight(viewport.scrollLeft + viewport.clientWidth < viewport.scrollWidth - 1);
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
            viewport.removeEventListener('scroll', update);
            document.body.classList.remove('report-scrolled');
        };
    }, [viewport]);

    return {
        compact, fullscreen, narrow, moreRight,
        toggleDensity: () => {
            const next = compact ? 'normal' : 'compact';
            viewport.style.removeProperty('--report-column');
            setDensity(next);
            saveSetting('localStorage', DENSITY, next);
        },
        toggleFullscreen: () => setFullscreen(value => !value),
        scrollRight: () => viewport.scrollBy({ left: Math.max(120, viewport.clientWidth - (viewport.querySelector('th')?.offsetWidth ?? 0)) }),
    };
}

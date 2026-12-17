import { useLayoutEffect, useRef } from 'react';
import type { RefObject } from 'react';

/**
 * Таблица — окно прокрутки до нижнего края экрана. Верх окна зависит от того, что над ним (перенос
 * фильтров, предупреждения, плашки страницы), поэтому измеряется: CSS берёт его из `--pl-scroll-top`.
 * Там же — тени у краёв, за которыми есть скрытые колонки. Пишется мимо React: прокрутка не
 * перерисовывает таблицу.
 */
export function useTableScroll(): { frameRef: RefObject<HTMLDivElement>; scrollRef: RefObject<HTMLDivElement> } {
    const frameRef = useRef<HTMLDivElement>(null);
    const scrollRef = useRef<HTMLDivElement>(null);

    useLayoutEffect(() => {
        const frame = frameRef.current;
        const scroll = scrollRef.current;
        const table = scroll?.firstElementChild;
        if (!frame || !scroll || !table) {
            return undefined;
        }
        const edges = (): void => {
            frame.toggleAttribute('data-more-left', scroll.scrollLeft > 1);
            frame.toggleAttribute('data-more-right', scroll.scrollLeft + scroll.clientWidth < scroll.scrollWidth - 1);
        };
        const measure = (): void => {
            frame.style.setProperty('--pl-scroll-top', `${Math.round(frame.getBoundingClientRect().top + window.scrollY)}px`);
            // Полоса прокрутки с рамкой: тени на неё не ложатся.
            frame.style.setProperty('--pl-bar-x', `${scroll.offsetHeight - scroll.clientHeight - scroll.clientTop}px`);
            frame.style.setProperty('--pl-bar-y', `${scroll.offsetWidth - scroll.clientWidth - scroll.clientLeft}px`);
            edges();
        };
        measure();
        // body меняет высоту вместе со всем, что над таблицей.
        const observer = new ResizeObserver(measure);
        [document.body, scroll, table].forEach((element) => observer.observe(element));
        scroll.addEventListener('scroll', edges, { passive: true });

        return () => {
            observer.disconnect();
            scroll.removeEventListener('scroll', edges);
        };
    }, []);

    return { frameRef, scrollRef };
}

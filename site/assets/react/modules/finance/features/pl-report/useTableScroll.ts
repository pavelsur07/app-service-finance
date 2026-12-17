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

    // После каждого рендера: фильтры и предупреждения над таблицей меняются вместе с отчётом,
    // а размеры самой таблицы при этом могут остаться прежними.
    useLayoutEffect(() => measure(frameRef.current, scrollRef.current));

    useLayoutEffect(() => {
        const frame = frameRef.current;
        const scroll = scrollRef.current;
        if (!frame || !scroll) {
            return undefined;
        }
        const observer = new ResizeObserver(() => measure(frame, scroll));
        [scroll, ...scroll.children].forEach((element) => observer.observe(element));
        const onScroll = (): void => markEdges(frame, scroll);
        scroll.addEventListener('scroll', onScroll, { passive: true });

        return () => {
            observer.disconnect();
            scroll.removeEventListener('scroll', onScroll);
        };
    }, []);

    return { frameRef, scrollRef };
}

function measure(frame: HTMLDivElement | null, scroll: HTMLDivElement | null): void {
    if (!frame || !scroll) {
        return;
    }
    frame.style.setProperty('--pl-scroll-top', `${Math.round(frame.getBoundingClientRect().top + window.scrollY)}px`);
    // Полоса прокрутки с рамкой: тени на неё не ложатся.
    frame.style.setProperty('--pl-bar-x', `${scroll.offsetHeight - scroll.clientHeight - scroll.clientTop}px`);
    frame.style.setProperty('--pl-bar-y', `${scroll.offsetWidth - scroll.clientWidth - scroll.clientLeft}px`);
    markEdges(frame, scroll);
}

function markEdges(frame: HTMLDivElement, scroll: HTMLDivElement): void {
    frame.toggleAttribute('data-more-left', scroll.scrollLeft > 1);
    frame.toggleAttribute('data-more-right', scroll.scrollLeft + scroll.clientWidth < scroll.scrollWidth - 1);
}

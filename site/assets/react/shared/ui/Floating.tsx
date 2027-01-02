import { useLayoutEffect, useRef } from 'react';
import type { ReactNode, RefObject } from 'react';
import { createPortal } from 'react-dom';
import { placePopover } from '@/placement.js';
import { menuLeft } from './menuLeft';

interface FloatingProps {
    anchor: RefObject<HTMLButtonElement>;
    close: () => void;
    children: ReactNode;
    reference?: boolean;
    alignEnd?: boolean;
}

export function Floating({ anchor, close, children, reference, alignEnd }: FloatingProps): JSX.Element {
    const ref = useRef<HTMLDivElement>(null);
    useLayoutEffect(() => {
        const button = anchor.current;
        const host = ref.current;
        const menu = host?.firstElementChild;
        if (!button || !host || !(menu instanceof HTMLElement)) return;
        const viewport = window.visualViewport;
        const overflow = document.body.style.overflow;
        let side: 'up' | 'down' | undefined;
        let height = 0;
        let width = 0;
        let minimum = 0;
        let maxHeight = 0;
        const place = (resize: boolean): void => {
            const rect = button.getBoundingClientRect();
            const x = viewport?.offsetLeft ?? 0;
            const y = viewport?.offsetTop ?? 0;
            const area = {
                width: viewport?.width ?? document.documentElement.clientWidth,
                height: viewport?.height ?? window.innerHeight,
            };
            const mobile = reference && document.documentElement.clientWidth < 768;
            if (reference) document.body.style.overflow = mobile ? 'hidden' : overflow;
            const style = menu.style;
            if (resize) {
                side = undefined;
                Object.assign(style, {
                    position: 'fixed',
                    margin: '0',
                    inset: 'auto',
                    maxHeight: 'none',
                    minWidth: reference ? '0' : '',
                    width: reference ? '400px' : '',
                    height: 'auto',
                    zIndex: '1090',
                });
                width = menu.offsetWidth;
                height = Math.max(menu.offsetHeight, reference && menu.querySelector('input[role=combobox]') ? 360 : 0);
                const list = menu.querySelector<HTMLElement>('[data-reference-list]');
                minimum = list ? menu.offsetHeight - list.offsetHeight + 180 : 180;
            }
            const bounds = { top: rect.top - y, bottom: rect.bottom - y, left: rect.left - x, right: rect.right - x };
            const p = placePopover({ anchor: bounds, width, height, viewport: area, side, grow: !reference, fixedWidth: true, minHeight: minimum });
            side = p.up ? 'up' : 'down';
            const left = alignEnd
                ? menuLeft({
                      anchor: bounds,
                      width: p.width,
                      area: {
                          left: Math.max(0, (button.closest('.page-wrapper')?.getBoundingClientRect().left ?? 0) - x),
                          right: area.width,
                      },
                  })
                : p.left;
            if (resize || !reference) maxHeight = p.maxHeight;
            const h = Math.min(height, maxHeight);
            const top = p.top ?? area.height - (p.bottom ?? 0) - (reference ? h : Math.min(menu.offsetHeight, h));
            style.width = (mobile ? area.width : p.width) + 'px';
            style.left = x + (mobile ? 0 : left) + 'px';
            // Обычное меню после запроса может вырасти. Верхнее крепим за нижний край.
            if (!reference && p.bottom !== null) {
                style.top = 'auto';
                style.bottom = window.innerHeight - y - area.height + p.bottom + 'px';
            } else {
                style.bottom = 'auto';
                style.top = y + (mobile ? 0 : Math.max(8, Math.min(top, area.height - h - 8))) + 'px';
            }
            style.maxHeight = (mobile ? area.height : maxHeight) + 'px';
            if (reference) style.height = (mobile ? area.height : h) + 'px';
            else style.overflowY = 'auto';
            style.overscrollBehavior = 'contain';
        };
        const resize = (): void => place(true);
        const scroll = (e: Event): void => {
            if (!(e.target instanceof Node && host.contains(e.target))) place(false);
        };
        resize();
        const observer = new IntersectionObserver(([entry]) => {
            if (!entry.isIntersecting) close();
        });
        observer.observe(button);
        window.addEventListener('scroll', scroll, true);
        window.addEventListener('resize', resize);
        viewport?.addEventListener('resize', resize);
        viewport?.addEventListener('scroll', scroll);
        return () => {
            observer.disconnect();
            if (reference) document.body.style.overflow = overflow;
            window.removeEventListener('scroll', scroll, true);
            window.removeEventListener('resize', resize);
            viewport?.removeEventListener('resize', resize);
            viewport?.removeEventListener('scroll', scroll);
        };
    }, [anchor, close, reference, alignEnd]);

    return createPortal(<div ref={ref}>{children}</div>, document.body);
}

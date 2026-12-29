import { useEffect, useRef } from 'react';

/**
 * Предупреждение об уходе с несохранёнными данными; возвращает «уходим намеренно».
 * `onLink` — переход по ссылке страницы вместо окна браузера спрашивает сам экран.
 */
export function useLeaveGuard(dirty: boolean, onLink?: (href: string) => void): () => void {
    const leaving = useRef(false);
    const linkHandler = useRef(onLink);
    useEffect(() => {
        linkHandler.current = onLink;
    });

    useEffect(() => {
        if (!dirty) {
            return undefined;
        }
        const warn = (event: BeforeUnloadEvent): void => {
            if (!leaving.current) {
                event.preventDefault();
                event.returnValue = '';
            }
        };
        const intercept = (event: MouseEvent): void => {
            const link = event.target instanceof Element ? event.target.closest<HTMLAnchorElement>('a[href]') : null;
            const plain = event.button === 0 && !event.metaKey && !event.ctrlKey && !event.shiftKey;
            if (linkHandler.current === undefined || leaving.current || event.defaultPrevented || !plain || link === null) {
                return;
            }
            if (link.target === '_blank' || link.hasAttribute('download') || link.hasAttribute('data-bs-toggle') || link.getAttribute('href')?.startsWith('#') === true) {
                return;
            }
            event.preventDefault();
            linkHandler.current(link.href);
        };
        window.addEventListener('beforeunload', warn);
        document.addEventListener('click', intercept);

        return () => {
            window.removeEventListener('beforeunload', warn);
            document.removeEventListener('click', intercept);
        };
    }, [dirty]);

    return () => {
        leaving.current = true;
    };
}

import { useCallback, useEffect, useState } from 'react';

export interface UrlState<T> {
    state: T;
    /** Новое состояние в адрес: запись в историю браузера, `replace` — без новой записи. */
    navigate: (next: T, replace?: boolean) => void;
    /** Адрес страницы с этим состоянием — для ссылок (новая вкладка, колёсико). */
    hrefFor: (next: T) => string;
}

/**
 * Состояние острова в адресе страницы: «Назад» и «Вперёд» браузера возвращают его.
 * `read` и `toSearch` — постоянные функции модуля (не создаются на каждый рендер);
 * `toSearch` отдаёт строку запроса с `?` или пустую строку.
 */
export function useUrlState<T>(read: (search: string) => T, toSearch: (state: T) => string): UrlState<T> {
    const [state, setState] = useState<T>(() => read(window.location.search));

    useEffect(() => {
        const onPop = (): void => setState(read(window.location.search));
        window.addEventListener('popstate', onPop);

        return () => window.removeEventListener('popstate', onPop);
    }, [read]);

    const hrefFor = useCallback((next: T): string => `${window.location.pathname}${toSearch(next)}`, [toSearch]);
    const navigate = useCallback((next: T, replace = false): void => {
        const href = hrefFor(next);
        // Тот же адрес (повторный клик по активному пресету) — без новой записи: «Назад» не топчется на месте.
        const same = href === `${window.location.pathname}${window.location.search}`;
        window.history[replace || same ? 'replaceState' : 'pushState'](null, '', href);
        setState(next);
    }, [hrefFor]);

    return { state, navigate, hrefFor };
}

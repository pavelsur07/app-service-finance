import { useEffect, useRef } from 'react';

/**
 * Якорь адреса (`#phrase-review`) после первой загрузки: блок появляется позже, чем браузер
 * ищет якорь, поэтому прокрутка — когда данные пришли, один раз.
 */
export function useScrollToHash(ready: boolean): void {
    const done = useRef(false);

    useEffect(() => {
        if (!ready || done.current) {
            return;
        }
        done.current = true;
        const id = decodeURIComponent(window.location.hash.slice(1));
        if (id !== '') {
            document.getElementById(id)?.scrollIntoView({ block: 'start' });
        }
    }, [ready]);
}

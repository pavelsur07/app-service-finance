import { useEffect, useRef } from 'react';

/** Предупреждение браузера об уходе с несохранёнными данными; возвращает «уходим намеренно». */
export function useLeaveGuard(dirty: boolean): () => void {
    const leaving = useRef(false);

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
        window.addEventListener('beforeunload', warn);

        return () => window.removeEventListener('beforeunload', warn);
    }, [dirty]);

    return () => {
        leaving.current = true;
    };
}

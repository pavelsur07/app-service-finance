import { useEffect, useRef } from 'react';

/** `active()` — экран ещё открыт: ответ, пришедший после ухода с него, не меняет чужой экран. */
export function useActive(): () => boolean {
    const ref = useRef(false);
    useEffect(() => {
        ref.current = true;

        return () => {
            ref.current = false;
        };
    }, []);

    return () => ref.current;
}

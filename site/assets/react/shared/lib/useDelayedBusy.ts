import { useEffect, useRef, useState } from 'react';

/** Скелет не показываем, если ответ пришёл быстрее: вспышка заметнее, чем пауза. */
export const BUSY_DELAY_MS = 300;
/** Показанный скелет держим хотя бы столько: мелькнувший на кадр выглядит как сбой. */
export const BUSY_MIN_MS = 300;

/**
 * Сколько ещё держать индикатор после конца загрузки: показан в `shownAt`, сейчас `now`.
 * Не показан (`null`) — снимать сразу.
 */
export function busyHoldMs(shownAt: number | null, now: number, min = BUSY_MIN_MS): number {
    return shownAt === null ? 0 : Math.max(0, shownAt + min - now);
}

/**
 * Индикатор долгой загрузки: включается, только если `loading` держится дольше `delay`,
 * и, раз показавшись, не гаснет раньше `min`. Для скелета первой загрузки и надписи
 * «Загружаю…»; повторная загрузка с прежними данными обходится без него (данные бледнеют).
 */
export function useDelayedBusy(loading: boolean, delay = BUSY_DELAY_MS, min = BUSY_MIN_MS): boolean {
    const [busy, setBusy] = useState(false);
    const shownAt = useRef<number | null>(null);

    useEffect(() => {
        if (loading) {
            if (busy) {
                return undefined;
            }
            const timer = window.setTimeout(() => {
                shownAt.current = Date.now();
                setBusy(true);
            }, delay);

            return () => window.clearTimeout(timer);
        }
        if (!busy) {
            return undefined;
        }
        const timer = window.setTimeout(() => {
            shownAt.current = null;
            setBusy(false);
        }, busyHoldMs(shownAt.current, Date.now(), min));

        return () => window.clearTimeout(timer);
    }, [loading, busy, delay, min]);

    return busy;
}

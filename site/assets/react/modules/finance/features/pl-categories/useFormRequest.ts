import { useEffect, useRef, useState } from 'react';
import { ApiError } from '@/api/client';

interface Run<T> {
    input: string;
    busy: boolean;
    data: T | null;
    error: string | null;
}

export interface FormRequestState<T> {
    busy: boolean;
    data: T | null;
    error: string | null;
    /** null — отказ или данные формы изменились раньше ответа. */
    start: (request: (signal: AbortSignal) => Promise<T>, fallback: string) => Promise<T | null>;
    /** Готовый ответ для данных `input`: форма вот-вот их примет. */
    show: (input: string, data: T) => void;
    clear: () => void;
}

/**
 * Запрос по текущим данным формы (`input` — они же строкой). После любой правки незаконченный запрос
 * отменяется, а ответ скрывается: на экране нет расчёта от других данных. Вернули прежние данные — виден их ответ.
 */
export function useFormRequest<T>(input: string): FormRequestState<T> {
    const [run, setRun] = useState<Run<T> | null>(null);
    const controller = useRef<AbortController | null>(null);
    useEffect(() => () => controller.current?.abort(), [input]);
    const current = run !== null && run.input === input ? run : null;

    return {
        busy: current?.busy ?? false,
        data: current?.data ?? null,
        error: current?.error ?? null,
        start: async (request, fallback) => {
            controller.current?.abort();
            const own = new AbortController();
            controller.current = own;
            const started: Run<T> = { input, busy: true, data: null, error: null };
            const settle = (next: Run<T> | null): void => setRun((latest) => (latest === started ? next : latest));
            setRun(started);
            try {
                const data = await request(own.signal);
                if (own.signal.aborted) {
                    settle(null);

                    return null;
                }
                settle({ input, busy: false, data, error: null });

                return data;
            } catch (error) {
                settle(own.signal.aborted ? null : { input, busy: false, data: null, error: error instanceof ApiError && error.status === 422 ? error.message : fallback });

                return null;
            }
        },
        show: (next, data) => setRun({ input: next, busy: false, data, error: null }),
        clear: () => {
            controller.current?.abort();
            setRun(null);
        },
    };
}

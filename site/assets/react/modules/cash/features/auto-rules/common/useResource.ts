import { useCallback, useEffect, useState } from 'react';
import { ApiError, apiFetch } from '@/api/client';

export interface Resource<T> {
    /** Последний успешный ответ; при перечитывании остаётся на экране до нового. */
    data: T | null;
    loading: boolean;
    error: string | null;
    /** Неверный адрес (422/400): повтор не поможет, поможет сброс параметров. */
    invalid: boolean;
    /** 404: правило, операция или кандидат исчезли — повтор не поможет. */
    notFound: boolean;
    reload: () => void;
}

/**
 * GET по адресу API: новый адрес отменяет прежний запрос (AbortController), на экран попадает
 * только последний ответ. Ошибка убирает данные: они от прежнего адреса.
 */
export function useResource<T>(url: string): Resource<T> {
    const [data, setData] = useState<T | null>(null);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<{ text: string; invalid: boolean; notFound: boolean } | null>(null);
    const [reloadKey, setReloadKey] = useState(0);

    useEffect(() => {
        const controller = new AbortController();
        setLoading(true);
        apiFetch<T>(url, { signal: controller.signal }).then(
            (next) => {
                setData(next);
                setError(null);
                setLoading(false);
            },
            (e: unknown) => {
                if (controller.signal.aborted) {
                    return;
                }
                setData(null);
                setError({
                    text: e instanceof ApiError ? e.message : 'Не удалось загрузить данные.',
                    invalid: e instanceof ApiError && (e.status === 422 || e.status === 400),
                    notFound: e instanceof ApiError && e.status === 404,
                });
                setLoading(false);
            },
        );

        return () => controller.abort();
    }, [url, reloadKey]);

    const reload = useCallback((): void => setReloadKey((key) => key + 1), []);

    return { data, loading, error: error?.text ?? null, invalid: error?.invalid ?? false, notFound: error?.notFound ?? false, reload };
}

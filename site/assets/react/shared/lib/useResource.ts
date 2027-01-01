import { useCallback, useEffect, useReducer, useRef, useState } from 'react';
import { ApiError, apiFetch } from '@/api/client';

export interface Resource<T> {
    /** Завершённый ответ для текущего адреса. Только он может менять навигацию. */
    currentData: T | null;
    /** Последний успешный ответ; при перечитывании остаётся на экране до нового. */
    data: T | null;
    /** Адрес, с которого загружены `data`: пока идёт новый запрос, отличается от текущего. */
    dataUrl: string | null;
    loading: boolean;
    error: string | null;
    /** Неверный адрес (422/400): повтор не поможет, поможет сброс параметров. */
    invalid: boolean;
    /** 403: нет доступа — повтор не поможет. */
    denied: boolean;
    /** 404: запись исчезла — повтор не поможет. */
    notFound: boolean;
    reload: () => void;
}

export interface ResourceError {
    text: string;
    invalid: boolean;
    denied: boolean;
    notFound: boolean;
}

export interface ResourceState<T> {
    data: T | null;
    dataUrl: string | null;
    loading: boolean;
    error: ResourceError | null;
}

export type ResourceAction<T> =
    | { type: 'started' }
    | { type: 'loaded'; data: T; url: string }
    | { type: 'failed'; error: ResourceError };

export function currentData<T>(state: ResourceState<T>, url: string): T | null {
    return !state.loading && state.dataUrl === url ? state.data : null;
}

export const INITIAL_RESOURCE: ResourceState<never> = { data: null, dataUrl: null, loading: true, error: null };

/** Переходы загрузки. Ошибка убирает данные: они от прежнего адреса. */
export function resourceReducer<T>(state: ResourceState<T>, action: ResourceAction<T>): ResourceState<T> {
    switch (action.type) {
        case 'started':
            return { ...state, loading: true };
        case 'loaded':
            return { data: action.data, dataUrl: action.url, loading: false, error: null };
        case 'failed':
            return { data: null, dataUrl: null, loading: false, error: action.error };
    }
}

export function toResourceError(error: unknown): ResourceError {
    if (!(error instanceof ApiError)) {
        return { text: 'Не удалось загрузить данные.', invalid: false, denied: false, notFound: false };
    }

    return {
        text: error.message,
        invalid: error.status === 422 || error.status === 400,
        denied: error.status === 403,
        notFound: error.status === 404,
    };
}

/**
 * GET по адресу API: новый адрес отменяет прежний запрос (AbortController), на экран попадает
 * только последний ответ. Прежние данные остаются до ответа — экран показывает их бледными.
 *
 * `onError` — для кодов, на которые экран отвечает сам (страница за концом списка, сменили
 * компанию): вернул `true` — ошибка не показывается, загрузка продолжается до нового адреса.
 */
export function useResource<T>(url: string, onError?: (error: ApiError) => boolean): Resource<T> {
    const [state, dispatch] = useReducer(resourceReducer<T>, INITIAL_RESOURCE);
    const [reloadKey, setReloadKey] = useState(0);

    // Последний обработчик без перезапроса: он меняется каждый рендер вместе с состоянием экрана.
    const errorHandler = useRef(onError);
    useEffect(() => {
        errorHandler.current = onError;
    });

    useEffect(() => {
        const controller = new AbortController();
        const settle = (action: ResourceAction<T>): void => {
            if (!controller.signal.aborted) {
                dispatch(action);
            }
        };
        dispatch({ type: 'started' });
        apiFetch<T>(url, { signal: controller.signal }).then(
            (data) => settle({ type: 'loaded', data, url }),
            (error: unknown) => {
                const handled = !controller.signal.aborted && error instanceof ApiError && errorHandler.current?.(error) === true;
                if (!handled) {
                    settle({ type: 'failed', error: toResourceError(error) });
                }
            },
        );

        return () => controller.abort();
    }, [url, reloadKey]);

    const reload = useCallback((): void => setReloadKey((key) => key + 1), []);

    return {
        currentData: currentData(state, url),
        data: state.data,
        dataUrl: state.dataUrl,
        loading: state.loading,
        error: state.error?.text ?? null,
        invalid: state.error?.invalid ?? false,
        denied: state.error?.denied ?? false,
        notFound: state.error?.notFound ?? false,
        reload,
    };
}

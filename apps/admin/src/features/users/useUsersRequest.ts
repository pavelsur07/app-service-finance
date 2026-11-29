import { useEffect, useRef, useState } from 'react';
import { ApiError } from '../../shared/api';

interface UsersRequest<T> {
  data: T | null;
  error: Error | null;
  loading: boolean;
  reload: () => void;
  updateData: (change: (data: T | null) => T | null) => void;
}

function isForbidden(error: unknown): boolean {
  return error instanceof ApiError && error.status === 403;
}

export function useUsersRequest<T>(
  key: string | null,
  load: (key: string, signal: AbortSignal) => Promise<T>,
  expire: () => void,
): UsersRequest<T> {
  const [version, setVersion] = useState(0);
  const active = useRef<AbortController | null>(null);
  const [state, setState] = useState<{
    key: string | null;
    data: T | null;
    error: Error | null;
    loading: boolean;
  }>({ key: null, data: null, error: null, loading: false });

  useEffect(() => {
    if (key === null) {
      setState({ key, data: null, error: null, loading: false });
      return;
    }
    const controller = new AbortController();
    active.current = controller;
    setState((previous) => ({
      ...previous,
      key,
      error: isForbidden(previous.error) ? previous.error : null,
      loading: true,
    }));
    void load(key, controller.signal).then(
      (data) => {
        if (!controller.signal.aborted)
          setState({ key, data, error: null, loading: false });
      },
      (error: unknown) => {
        if (controller.signal.aborted) return;
        if (error instanceof ApiError && error.status === 401) {
          expire();
          return;
        }
        setState((previous) => ({
          ...previous,
          data:
            error instanceof ApiError && [403, 404].includes(error.status)
              ? null
              : previous.data,
          key,
          error: isForbidden(previous.error)
            ? previous.error
            : error instanceof Error
              ? error
              : new Error('Не удалось выполнить запрос.'),
          loading: false,
        }));
      },
    );
    return () => {
      controller.abort();
      if (active.current === controller) active.current = null;
    };
  }, [key, version, load, expire]);

  return {
    data: state.data,
    error: state.key === key || isForbidden(state.error) ? state.error : null,
    loading: key !== null && (state.key !== key || state.loading),
    reload: () => {
      active.current?.abort();
      setVersion((current) => current + 1);
    },
    updateData: (change) =>
      setState((previous) => ({ ...previous, data: change(previous.data) })),
  };
}

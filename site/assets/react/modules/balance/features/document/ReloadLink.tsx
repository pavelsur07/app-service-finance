import { ApiError } from '@/api/client';

export const isConflict = (error: unknown): boolean => error instanceof ApiError && error.status === 409;

/** Документ изменили в другом окне: увидеть это можно, только открыв его заново. */
export function ReloadLink(): JSX.Element {
    return <> <button type="button" className="btn btn-link p-0 align-baseline" onClick={() => window.location.reload()}>Обновить страницу</button></>;
}

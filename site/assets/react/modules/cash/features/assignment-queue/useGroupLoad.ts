import { useEffect, useRef, useState } from 'react';
import type { QueueState } from './queue';
import { groupRows } from './queue.api';
import type { QueueRow } from './queue.types';

export interface GroupLoad {
    /** Группа, строки которой загружаются для выбора в текущем отборе. */
    loadingKey: string | null;
    load: (key: string) => void;
}

interface Handlers {
    onRows: (rows: QueueRow[]) => void;
    onError: (error: unknown) => void;
}

/** Строки группы для выбора целиком. Смена отбора отменяет загрузку: её ответ и ошибка к новому отбору не относятся. */
export function useGroupLoad(state: QueueState, scope: string, handlers: Handlers): GroupLoad {
    const [request, setRequest] = useState<{ scope: string; key: string } | null>(null);
    const key = request?.scope === scope ? request.key : null;
    // Обработчики — на момент ответа: пока грузили, выбор могли изменить.
    const latest = useRef({ state, handlers });
    useEffect(() => {
        latest.current = { state, handlers };
    });

    useEffect(() => {
        if (key === null) return undefined;
        const controller = new AbortController();
        const settle = (done: () => void): void => {
            if (controller.signal.aborted) return;
            setRequest(null);
            done();
        };
        groupRows(latest.current.state, key, controller.signal).then(
            (rows) => settle(() => latest.current.handlers.onRows(rows)),
            (error: unknown) => settle(() => latest.current.handlers.onError(error)),
        );

        return () => {
            controller.abort();
            // Следующий запрос мог уже встать на место этого.
            setRequest((now) => (now?.scope === scope && now.key === key ? null : now));
        };
    }, [scope, key]);

    return { loadingKey: key, load: (next) => setRequest({ scope, key: next }) };
}

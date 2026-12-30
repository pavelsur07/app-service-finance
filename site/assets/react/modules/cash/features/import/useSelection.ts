import { useRef, useState } from 'react';
import type { ImportApi, Marks, Plan } from './import.api';
import { bulkDone, isMarked, mark, marksOf, startSelection, withPage } from './selection';
import type { SelectionState } from './selection';

export interface Selection {
    isSelected: (rowId: string) => boolean;
    /** Выбрано во всём файле. */
    count: number;
    busy: boolean;
    /** Массовое действие ещё не дошло до экрана: флажки и запуск выключены. */
    locked: boolean;
    toggle: (rowId: string, selected: boolean) => void;
    all: (operation: 'all' | 'none') => void;
    /** Отметки для запуска импорта. */
    marks: () => Marks;
    /** После отправки всех отметок: иначе новая страница прочитается раньше них. */
    settled: () => Promise<void>;
}

/**
 * Выбор обновлений: отметка уходит на сервер сразу и по одной, поэтому переживает листание, отбор и перезагрузку.
 * Сбой возвращает флажок на место.
 */
export function useSelection(plan: Plan, api: ImportApi, onError: (error: unknown) => void, reload: () => void): Selection {
    const [stored, setStored] = useState(() => startSelection(plan));
    const [pending, setPending] = useState(0);
    const queue = useRef<Promise<void>>(Promise.resolve());
    const state = withPage(stored, plan);
    if (state !== stored) {
        setStored(state);
    }

    const send = (request: () => Promise<{ selected_count: number }>, onDone: (count: number) => void, onFail: (state: SelectionState) => SelectionState): void => {
        setPending((value) => value + 1);
        queue.current = queue.current.then(request).then(({ selected_count: count }) => onDone(count), (error: unknown) => {
            setStored(onFail);
            onError(error);
        }).finally(() => setPending((value) => value - 1));
    };

    return {
        isSelected: (row) => isMarked(state, row),
        count: state.count,
        busy: pending > 0,
        locked: state.bulk !== null,
        toggle: (row, selected) => {
            setStored((previous) => mark(previous, row, selected));
            send(
                () => api.select({ plan_id: plan.plan_id, visible: [row], selected: selected ? [row] : [] }, 'page'),
                (count) => setStored((previous) => ({ ...previous, count })),
                (previous) => mark(previous, row, !selected),
            );
        },
        all: (operation) => {
            setStored((previous) => ({ ...previous, bulk: 'sending' }));
            send(
                () => api.select({ plan_id: plan.plan_id, visible: [], selected: [] }, operation),
                () => {
                    setStored(bulkDone);
                    reload();
                },
                (previous) => ({ ...previous, bulk: null }),
            );
        },
        marks: () => marksOf(state),
        settled: () => queue.current,
    };
}

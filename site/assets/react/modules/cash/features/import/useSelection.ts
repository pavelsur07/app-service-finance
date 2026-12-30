import { useRef, useState } from 'react';
import type { ImportApi, Marks, Plan } from './import.api';

export interface Selection {
    isSelected: (rowId: string) => boolean;
    /** Выбрано во всём файле. */
    count: number;
    busy: boolean;
    toggle: (rowId: string, selected: boolean) => void;
    all: (operation: 'all' | 'none') => void;
    /** Отметки страницы для запуска импорта. */
    marks: () => Marks;
    /** После отправки всех отметок: иначе новая страница прочитается раньше них. */
    settled: () => Promise<void>;
}

/**
 * Выбор обновлений: отметка уходит на сервер сразу и по одной, поэтому переживает листание, отбор и «Назад».
 * Сбой возвращает флажок на место.
 */
export function useSelection(plan: Plan, api: ImportApi, onError: (error: unknown) => void, reload: () => void): Selection {
    const [local, setLocal] = useState<{ base: Plan; rows: Readonly<Record<string, boolean>>; count: number }>({ base: plan, rows: {}, count: plan.selected_count });
    const [pending, setPending] = useState(0);
    const queue = useRef<Promise<void>>(Promise.resolve());
    const state = local.base === plan ? local : { base: plan, rows: {}, count: plan.selected_count };
    const current = useRef(plan);
    current.current = plan;
    const isSelected = (row: string): boolean => state.rows[row] ?? plan.items.find((item) => item.row_id === row)?.selected ?? false;

    const update = (row: string | null, selected: boolean, count?: number): void => setLocal((previous) => {
        const base = previous.base === current.current ? previous : { base: current.current, rows: {}, count: current.current.selected_count };

        return { base: base.base, rows: row === null ? base.rows : { ...base.rows, [row]: selected }, count: count ?? base.count };
    });
    const send = (request: () => Promise<{ selected_count: number }>, onDone: (count: number) => void, onFail: () => void): void => {
        setPending((value) => value + 1);
        queue.current = queue.current.then(request).then(({ selected_count: count }) => onDone(count), (error: unknown) => {
            onFail();
            onError(error);
        }).finally(() => setPending((value) => value - 1));
    };

    return {
        isSelected,
        count: state.count,
        busy: pending > 0,
        toggle: (row, selected) => {
            update(row, selected);
            send(
                () => api.select({ plan_id: plan.plan_id, visible: [row], selected: selected ? [row] : [] }, 'page'),
                (count) => update(null, false, count),
                () => update(row, !selected),
            );
        },
        all: (operation) => send(() => api.select({ plan_id: plan.plan_id, visible: [], selected: [] }, operation), reload, () => undefined),
        marks: () => {
            const visible = plan.items.filter((item) => item.action === 'update_description').map((item) => item.row_id);

            return { plan_id: plan.plan_id, visible, selected: visible.filter(isSelected) };
        },
        settled: () => queue.current,
    };
}

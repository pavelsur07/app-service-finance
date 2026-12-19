import { useEffect, useRef, useState } from 'react';
import { ApiError } from '@/api/client';
import { chunks, expected, successText } from './assignment';
import type { CashApi } from './transactions.api';
import type { Assignment, Found, Notice, Target, Value } from './transactions.types';

interface Actions {
    busy: boolean;
    assign: (field: Assignment['field'], value: Value, label: string, rows: Target[]) => void;
    remove: (ids: string[], single?: boolean) => Promise<void>;
}

export function useFound(api: CashApi, search: string, enabled: boolean, notify: (notice: Notice) => void, data: unknown): Found | undefined {
    const [result, setResult] = useState<{ search: string; data: unknown; found: Found }>();
    useEffect(() => {
        if (!enabled) return undefined;
        const controller = new AbortController();
        api.ids(search, controller.signal).then((found) => {
            if (!controller.signal.aborted) setResult({ search, data, found });
        }, () => {
            if (!controller.signal.aborted) notify({ variant: 'danger', text: 'Не удалось получить все операции.' });
        });

        return () => controller.abort();
    }, [api, search, enabled, notify, data]);

    return enabled && result?.search === search && result.data === data ? result.found : undefined;
}

type Job = { field: Assignment['field']; items: Assignment['items']; label: string }
    | { field: 'delete' | 'restore'; ids: string[]; single?: boolean };

export function useAssignment(api: CashApi, reload: () => void, notify: (notice: Notice | null) => void): Actions {
    const running = useRef(false);
    const [busy, setBusy] = useState(false);

    const run = async (job: Job, undo = false): Promise<void> => {
        if (running.current) return;
        running.current = true;
        setBusy(true);
        notify(null);
        const previous: Assignment['items'] = [];
        const deleted: string[] = [];
        const total = 'items' in job ? job.items.length : job.ids.length;
        const verb = undo ? 'Отменено' : job.field === 'delete' ? 'Удалено' : 'Назначено';
        let done = 0;
        const progress = (): void => {
            if (total > 100) notify({ variant: 'warning', text: `${verb} ${done} из ${total}.` });
        };
        let failure = '';
        try {
            if ('items' in job) {
                for (const items of chunks(job.items)) {
                    progress();
                    const response = await api.assign({ field: job.field, items });
                    const written = new Map(items.map((item) => [item.id, item.value]));
                    previous.push(...response.previous.map((item) => ({ ...item, expected: written.get(item.id) ?? null })));
                    done += items.length;
                }
            } else {
                for (const ids of chunks(job.ids)) {
                    progress();
                    if (job.field === 'restore') {
                        await api.restore(ids);
                    } else {
                        if (job.single) await api.remove(ids[0]);
                        else await api.bulkRemove(ids);
                        deleted.push(...ids);
                    }
                    done += ids.length;
                }
            }
        } catch (e) {
            failure = e instanceof ApiError && e.status !== 0 ? e.message : 'Не удалось подтвердить результат. Обновите список.';
        } finally {
            running.current = false;
            setBusy(false);
        }
        const reverse: Job | null = undo ? null : 'items' in job && previous.length
            ? { field: job.field, items: previous, label: job.label }
            : deleted.length ? { field: 'restore', ids: deleted } : null;
        const text = undo ? 'Действие отменено.' : 'items' in job
            ? successText(job.field, job.label, previous.length)
            : `Удалено операций: ${deleted.length}.`;
        notify({
            variant: failure ? 'danger' : 'success',
            text: failure ? `${done ? `${verb} ${done} из ${total}. ` : ''}${failure}` : text,
            undo: reverse ? () => { void run(reverse, true); } : undefined,
        });
        if (done) reload();
    };

    return {
        busy,
        assign: (field, value, label, rows) => {
            void run({ field, label, items: rows.map((row) => ({ id: row.id, value, expected: expected(row, field) })) });
        },
        remove: (ids, single) => run({ field: 'delete', ids, single }),
    };
}

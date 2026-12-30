import { useEffect, useRef, useState } from 'react';
import { apiFetch } from '@/api/client';
import { useResource } from '@/react/shared/lib/useResource';
import type { Resource } from '@/react/shared/lib/useResource';
import { decisionError, isPageDone, isRefusal, mergeDecision } from './review';
import { operationUrl } from './review.api';
import type { Review } from './review.api';

export interface Decision {
    /** Ключ строки или группы: у него показывается ошибка. */
    key: string;
    month: string;
    ids: string[];
    request: () => Promise<Review>;
}

export interface ReviewState {
    /** `data` — страница с уже применёнными решениями. */
    resource: Resource<Review>;
    /** Операции, решение по которым ещё в пути. */
    busy: ReadonlySet<string>;
    errors: Readonly<Record<string, string>>;
    decide: (decision: Decision) => void;
}

/**
 * Решения уходят по одному в порядке нажатий: иначе счётчик показал бы более ранний ответ. Ответ меняет строки на месте;
 * сбой одного не трогает остальные. Решена вся страница нерешённых — список перечитывается, когда уйдут все.
 *
 * `onLost` — отказ, который негде показать: группа перечитана вместе со страницей или строка выпала из проверки.
 */
export function useReview(url: string, showAll: boolean, onLost: (text: string) => void): ReviewState {
    const resource = useResource<Review>(url);
    const { data, loading, reload } = resource;
    const [patched, setPatched] = useState<{ base: Review; view: Review } | null>(null);
    const [busy, setBusy] = useState<ReadonlySet<string>>(new Set());
    const [errors, setErrors] = useState<Readonly<Record<string, string>>>({});
    const queue = useRef<Promise<void>>(Promise.resolve());
    /** То же, что `busy`, но сразу: второе нажатие может прийти до перерисовки. */
    const sent = useRef(new Set<string>());
    /** Строка, от которой фокус идёт к следующей нерешённой; '' — к первой в карточке (группа). */
    const focusFrom = useRef<string | null>(null);
    const outdated = useRef(false);
    const now = useRef({ data, url, loading });
    now.current = { data, url, loading };
    const applied = patched !== null && patched.base === data;
    const view = applied ? patched.view : data;
    const idle = busy.size === 0;

    useEffect(() => {
        if (idle && !loading && (outdated.current || (applied && !showAll && view !== null && isPageDone(view)))) {
            outdated.current = false;
            reload();
        }
    }, [idle, loading, applied, showAll, view, reload]);

    useEffect(() => {
        const from = focusFrom.current;
        focusFrom.current = null;
        if (from !== null) {
            focusNext(from);
        }
    }, [patched]);

    // Решение записалось, а ответ потерялся: свежая страница это показала, ошибка больше не верна.
    useEffect(() => {
        const settled = new Set(data?.items.filter((row) => row.verdict !== null).map((row) => row.id));
        setErrors((current) => without(current, (key) => settled.has(key)));
    }, [data]);

    // Уйти со страницы раньше — потерять решения, которые ещё не отправлены.
    useEffect(() => {
        const warn = (event: BeforeUnloadEvent): void => event.preventDefault();
        if (!idle) {
            window.addEventListener('beforeunload', warn);
        }

        return () => window.removeEventListener('beforeunload', warn);
    }, [idle]);

    const merge = (response: Review, ids: string[]): void => {
        // Месяц закрыли в другом окне: решать больше нечего на всей странице.
        outdated.current ||= response.closed;
        setPatched((previous) => {
            const base = now.current.data;
            if (base === null || base.month !== response.month) {
                return previous;
            }

            return { base, view: mergeDecision(previous?.base === base ? previous.view : base, response, ids) };
        });
    };

    const decide = ({ key, month, ids, request }: Decision): void => {
        if (ids.some((id) => sent.current.has(id))) {
            return;
        }
        const single = key === ids[0];
        const from = now.current;
        ids.forEach((id) => sent.current.add(id));
        setBusy(new Set(sent.current));
        setErrors((current) => without(current, (name) => name === key));
        queue.current = queue.current.then(async () => {
            try {
                const response = await request();
                focusFrom.current = hasFocus(single ? `tx-${key}` : key) ? (single ? key : '') : null;
                // Группу решили после сбоя у одной из её строк: ошибка строки тоже снята.
                setErrors((current) => without(current, (name) => ids.includes(name)));
                merge(response, ids);
            } catch (error) {
                const text = decisionError(error);
                if (!isRefusal(error)) {
                    setErrors((current) => ({ ...current, [key]: text }));
                } else if (!single) {
                    outdated.current = true;
                    onLost(text);
                } else {
                    await apiFetch<Review>(operationUrl(month, key)).then((fresh) => {
                        merge(fresh, ids);
                        if (fresh.items.length === 0) {
                            onLost(text);
                        }
                    }, () => undefined);
                    setErrors((current) => ({ ...current, [key]: text }));
                }
            } finally {
                // Пока решение шло, страницу перечитали или открыли другую: она могла прочитаться до него.
                outdated.current ||= now.current.url !== from.url || now.current.data !== from.data || now.current.loading;
                ids.forEach((id) => sent.current.delete(id));
                setBusy(new Set(sent.current));
            }
        });
    };

    return { resource: { ...resource, data: view }, busy, errors, decide };
}

const ROOT = '.vf-category-review';

const without = (errors: Readonly<Record<string, string>>, drop: (key: string) => boolean): Readonly<Record<string, string>> => Object.fromEntries(Object.entries(errors).filter(([key]) => !drop(key)));

/** Фокус в решённой строке или группе либо нигде: работу в другом месте экрана ответ не прерывает. */
function hasFocus(id: string): boolean {
    const active = document.activeElement;

    return active === null || active === document.body || document.getElementById(id)?.contains(active) === true;
}

function focusNext(from: string): void {
    const rows = [...document.querySelectorAll<HTMLElement>(`${ROOT} .vf-review-row`)];
    const at = rows.findIndex((node) => node.id === `tx-${from}`);
    const row = from === '' ? document.querySelector(ROOT) : at < 0 ? undefined : rows.slice(at).find((node) => !node.classList.contains('vf-review-row--decided'));
    row?.querySelector<HTMLElement>('.vf-review-verdict button')?.focus({ preventScroll: from === '' });
}

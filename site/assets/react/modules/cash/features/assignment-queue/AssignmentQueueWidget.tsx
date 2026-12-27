import { useEffect, useMemo, useRef, useState } from 'react';
import { ApiError } from '@/api/client';
import { treeFromFlat } from '@/dds_tree_rows.js';
import { creationKey } from '@/react/shared/lib/creationKey';
import { useResource } from '@/react/shared/lib/useResource';
import { useUrlState } from '@/react/shared/lib/useUrlState';
import { Modal } from '@/react/shared/ui/Modal';
import { errorText } from '@/react/shared/ui/Notice';
import type { Notice } from '@/react/shared/ui/Notice';
import { totalPages } from '@/react/shared/ui/pagination';
import { appliedChips, toSearch, without } from '../transactions-list/filters';
import type { Filters } from '../transactions-list/filters';
import { ROUTES } from '../transactions-list/transactions.api';
import { AssignmentQueueView } from './AssignmentQueueView';
import { CategoryPanel } from './CategoryPanel';
import { PlanDialog } from './PlanDialog';
import { BATCH_LIMIT, countReasons, queueSearch, queueUrl, readQueue, selectionFlow, suggestedCategories } from './queue';
import type { Selection } from './queue';
import { LAST_BATCH_URL, assignmentApi, groupRows, groupUrl } from './queue.api';
import type { AssignmentPageProps, Batch, Plan, QueuePage, QueueRow } from './queue.types';

const EMPTY: Selection = new Map();

/** Ответ не получен или сервер упал: результат неизвестен, повторять можно только с тем же ключом. */
const unknownResult = (e: unknown): boolean => !(e instanceof ApiError) || e.status === 0 || e.status >= 500 || e.code === 'invalid_response';

/** Остров «Разнести операции»: выбор → план → подтверждение → отмена. */
export function AssignmentQueueWidget(props: AssignmentPageProps): JSX.Element {
    const { state, navigate, hrefFor } = useUrlState(readQueue, queueSearch);
    const queue = useResource<QueuePage>(queueUrl(state));
    const lastBatch = useResource<{ batch: Batch | null }>(LAST_BATCH_URL);
    const api = useMemo(() => assignmentApi(props.csrfToken), [props.csrfToken]);
    const tree = useMemo(() => treeFromFlat(props.categories), [props.categories]);

    // Выбор относится к отбору и вкладке: другие фильтры — другой выбор. Страница и вид его не сбрасывают.
    const scope = toSearch(state.filters, 1) + state.tab;
    const [picked, setPicked] = useState<{ scope: string; rows: Selection }>({ scope, rows: EMPTY });
    const selection = picked.scope === scope ? picked.rows : EMPTY;
    // Строки группы приходят позже клика: добавляем их к выбору на момент ответа, а не клика.
    const current = useRef({ scope, selection });
    useEffect(() => {
        current.current = { scope, selection };
    });

    const [recentIds, setRecentIds] = useState(props.recentCategoryIds);
    const [notice, setNotice] = useState<Notice | null>(null);
    const [hiddenBatch, setHiddenBatch] = useState<string | null>(null);
    const [loadingKey, setLoadingKey] = useState<string | null>(null);
    const [panelOpen, setPanelOpen] = useState(false);
    const [dialog, setDialog] = useState<{ plan: Plan; key: string; error: string | null } | null>(null);
    const [revision, setRevision] = useState(0);
    const [busy, setBusy] = useState(false);
    const running = useRef(false);

    const { data, loading } = queue;
    // Последние строки страницы разнесли — на последнюю непустую.
    useEffect(() => {
        if (!loading && data !== null && data.total > 0 && state.page > totalPages(data.total, data.limit)) {
            navigate({ ...state, page: totalPages(data.total, data.limit) }, true);
        }
    }, [data, loading, state, navigate]);

    const toggle = (rows: readonly QueueRow[], checked: boolean): void => {
        const next = new Map(current.current.selection);
        for (const row of rows) {
            if (checked) next.set(row.id, row);
            else next.delete(row.id);
        }
        if (next.size > BATCH_LIMIT) {
            setNotice({ variant: 'warning', text: `За раз — до ${BATCH_LIMIT} операций. Назначьте статью выбранным и продолжите.` });

            return;
        }
        setPicked({ scope, rows: next });
    };
    const clear = (): void => setPicked({ scope, rows: EMPTY });
    const refresh = (): void => {
        clear();
        setRevision((n) => n + 1);
        queue.reload();
        lastBatch.reload();
    };

    /** Одна запись за раз: второй клик не отправит второй запрос. */
    const run = async (job: () => Promise<void>): Promise<void> => {
        if (running.current) return;
        running.current = true;
        setBusy(true);
        setNotice(null);
        try {
            await job();
        } finally {
            running.current = false;
            setBusy(false);
        }
    };

    const prepare = (categoryId: string): Promise<void> => run(async () => {
        setPanelOpen(false);
        try {
            setDialog({ plan: await api.prepare(categoryId, [...selection.keys()]), key: creationKey(), error: null });
        } catch (e) {
            setNotice({ variant: 'danger', text: errorText(e) });
        }
    });

    const confirm = (): Promise<void> => run(async () => {
        if (dialog === null) return;
        try {
            const batch = await api.confirm(dialog.plan, dialog.key);
            setRecentIds((ids) => [batch.category.id, ...ids.filter((id) => id !== batch.category.id)].slice(0, 5));
            setHiddenBatch(null);
            setDialog(null);
            refresh();
        } catch (e) {
            if (unknownResult(e)) {
                setDialog({ ...dialog, error: 'Ответ не получен. Нажмите «Повторить»: дважды статья не назначится.' });

                return;
            }
            setDialog(null);
            const reasons = e instanceof ApiError ? countReasons(Object.values(e.fields ?? {})).map(({ message, count }) => `${message} — ${count}`) : [];
            setNotice({ variant: 'danger', text: [errorText(e), ...reasons].join(' ') });
            // Спорные строки снимаем с выбора: остальные можно подтвердить новым планом.
            const disputed = new Set(e instanceof ApiError ? Object.keys(e.fields ?? {}) : []);
            refresh();
            if (disputed.size > 0) {
                setPicked({ scope, rows: new Map([...selection].filter(([id]) => !disputed.has(id))) });
            }
        }
    });

    const last = lastBatch.data?.batch ?? null;
    const undo = (): Promise<void> => run(async () => {
        if (last === null) return;
        try {
            const batch = await api.undo(last.id);
            setNotice({ variant: 'success', text: `Назначение статьи «${batch.category.name}» отменено: ${batch.count}.` });
        } catch (e) {
            const reasons = e instanceof ApiError ? countReasons(Object.values(e.fields ?? {})).map(({ message, count }) => `${message} — ${count}`) : [];
            setNotice({ variant: 'danger', text: [errorText(e, 'Ответ не получен. Проверьте список.'), ...reasons].join(' ') });
        }
        refresh();
    });

    const flow = selectionFlow(selection);
    const named = (ids: readonly string[]): { id: string; name: string }[] => ids.flatMap((id) => props.categories.filter((c) => c.id === id && (flow === null || c.flow === 'both' || c.flow === flow)));
    const panel = (
        <CategoryPanel
            tree={tree}
            suggested={named(suggestedCategories(selection).map(({ id }) => id))}
            recent={named(recentIds)}
            flow={flow}
            disabled={busy || loading || loadingKey !== null || selection.size === 0}
            onChoose={(id) => void prepare(id)}
        />
    );
    const setFilters = (filters: Filters): void => navigate({ ...state, filters, page: 1 });
    const counterpartyName = (id: string): string | null => data?.groups.find((g) => g.counterparty?.id === id)?.counterparty?.name ?? data?.rows.find((r) => r.counterparty?.id === id)?.counterparty?.name ?? null;

    return (
        <>
            <AssignmentQueueView
                state={state}
                data={data}
                loading={loading}
                error={queue.invalid ? 'В адресе страницы неверный фильтр.' : queue.error}
                invalid={queue.invalid}
                canWrite={props.canWrite}
                busy={busy}
                foreign={[data?.company_id, last?.company_id].some((id) => id !== undefined && id !== props.companyId)}
                applied={{
                    items: appliedChips(state.filters, { accounts: props.accounts, categories: props.categories, counterpartyName }).map((chip) => {
                        const filters = without(state.filters, chip.keys);

                        return { label: chip.label, href: hrefFor({ ...state, filters, page: 1 }), onRemove: () => setFilters(filters) };
                    }),
                    resetHref: hrefFor({ ...state, filters: {}, page: 1 }),
                    onResetAll: () => setFilters({}),
                }}
                registryHref={`${ROUTES.index}${toSearch(state.filters, 1)}`}
                notice={notice}
                onNoticeClose={() => setNotice(null)}
                last={last?.id === hiddenBatch ? null : last}
                onUndo={() => void undo()}
                onLastClose={() => setHiddenBatch(last?.id ?? null)}
                selection={selection}
                onClear={clear}
                rows={{
                    loadingKey,
                    revision,
                    rowsUrl: (key) => groupUrl(state, key),
                    onToggle: toggle,
                    onToggleGroup: (part, checked) => {
                        if (!checked) {
                            toggle([...selection.values()].filter((row) => row.group === part.key), false);

                            return;
                        }
                        setLoadingKey(part.key);
                        groupRows(state, part.key).then(
                            // Пока грузили, отбор могли сменить: строки прежнего отбора не выбираем.
                            (rows) => {
                                if (current.current.scope !== scope) return;
                                // Группы больше нет: её разнесли или компанию сменили в соседней вкладке.
                                if (rows.length === 0) refresh();
                                else toggle(rows, true);
                            },
                            (e: unknown) => setNotice({ variant: 'danger', text: errorText(e) }),
                        ).finally(() => setLoadingKey(null));
                    },
                }}
                panel={panel}
                onOpenPanel={() => setPanelOpen(true)}
                hrefFor={hrefFor}
                onNavigate={(next) => navigate(next)}
                onReload={queue.reload}
            />
            {panelOpen && <Modal title="Выберите статью" onClose={() => setPanelOpen(false)} scrollable>{panel}</Modal>}
            {dialog !== null && <PlanDialog plan={dialog.plan} error={dialog.error} busy={busy} onConfirm={() => void confirm()} onClose={() => {
                setDialog(null);
                // Исход неизвестен — список перечитываем: статья могла уже назначиться.
                if (dialog.error !== null) refresh();
            }} />}
        </>
    );
}

import { useEffect, useMemo, useRef, useState } from 'react';
import { treeFromFlat } from '@/dds_tree_rows.js';
import { ConfirmCategory } from './AssignmentControls';
import { eligible, target } from './assignment';
import { useAssignment, useFound } from './useAssignment';
import { ApiError } from '@/api/client';
import type { PickerItem } from '@/react/shared/filters/ListPicker';
import { useNextNotice } from '@/react/shared/lib/nextNotice';
import { appliedChips, toSearch, without } from './filters';
import type { Filters } from './filters';
import { AutoRuleDialog, ConfirmDialog } from './TransactionDialogs';
import { TransactionsView } from './TransactionsView';
import type { RowAction } from './TransactionsView';
import { cashApi } from './transactions.api';
import type { Notice, Target, TransactionRow, TransactionsPageProps } from './transactions.types';
import { useBalanceStatuses } from './useBalanceStatuses';
import { useTransactions } from './useTransactions';

type Dialog =
    | { kind: 'category'; rows: Target[]; id: string; label: string }
    | { kind: 'delete'; row: TransactionRow }
    | { kind: 'bulkDelete'; ids: string[] }
    | { kind: 'autoRule'; id: string }
    | { kind: 'createFrom'; id: string; warning: string };

const errorText = (e: unknown, fallback: string): string => (e instanceof ApiError && e.status !== 0 ? e.message : fallback);

/** Остров «Операции ДДС»: состояние в адресе, действия через `/api/cash/*`, после изменения — перечитать страницу. */
export function TransactionsWidget(props: TransactionsPageProps): JSX.Element {
    const list = useTransactions();
    const { balance, unavailable } = useBalanceStatuses(list.data);
    const api = useMemo(() => cashApi(props.csrfToken), [props.csrfToken]);
    const rootRef = useRef<HTMLDivElement>(null);
    const [dialog, setDialog] = useState<Dialog | null>(null);
    const arrived = useNextNotice();
    const [notice, setNotice] = useState<Notice | null>(arrived === null ? null : { variant: 'success', text: arrived });
    const [busyIds, setBusyIds] = useState<ReadonlySet<string>>(new Set());
    // Выбор принадлежит загруженному ответу: новая страница, фильтр или перечитывание его сбрасывают,
    // а пока идёт загрузка, на экране чужие для нового адреса строки — выбора нет.
    const [selection, setSelection] = useState<{ data: unknown; ids: ReadonlySet<string>; all?: Target[] }>({ data: null, ids: new Set() });
    const selected = selection.data === list.data && !list.loading ? selection.ids : new Set<string>();
    const tree = useMemo(() => treeFromFlat(props.categories), [props.categories]);
    const actions = useAssignment(api, list.reload, setNotice);
    const pageRows = (list.data?.items ?? []).filter((row) => row.transfer_id === null);
    const all = selection.data === list.data && !list.loading ? selection.all : undefined;
    const targets = all ?? pageRows.filter((row) => selected.has(row.id)).map(target);
    const found = useFound(api, toSearch(list.filters, 1),
        props.canWrite && !all && selected.size > 0 && selected.size === pageRows.length && (list.data?.total ?? 0) > pageRows.length, setNotice, list.data);
    const chooseCategory = (id: string, rows?: Target[]): void => {
        const label = props.categories.find((category) => category.id === id)?.name ?? '';
        const selected = eligible(rows ?? targets);
        if (selected.length === 0) return;
        if (rows) {
            actions.assign('category', id, label, selected);
        } else {
            setDialog({ kind: 'category', rows: targets, id, label });
        }
    };
    const [picked, setPicked] = useState<PickerItem[]>([]);
    // Окно относится к странице, на которой его открыли: «Назад» или смена фильтров его закрывают,
    // иначе подтверждение удаления отправило бы строки прежней страницы.
    const pageKey = toSearch(list.filters, list.page);
    useEffect(() => setDialog(null), [pageKey]);
    // «Создать на основании» — по одной операции за раз: ответ второй не подменит операцию в подтверждении первой.
    const creating = useRef(false);

    const counterpartyName = (id: string): string | null => {
        const known = [...picked, ...props.counterparties].find((c) => c.id === id)?.label;

        return known ?? list.data?.items.find((r) => r.counterparty?.id === id)?.counterparty?.name ?? null;
    };

    const setFilters = (filters: Filters): void => {
        setNotice(null);
        list.setFilters(filters);
    };

    const select = (ids: ReadonlySet<string>): void => setSelection({ data: list.data, ids });

    /** Запрос по строке: кнопки строки выключены, пока он идёт; ошибка — сообщением над таблицей. */
    const rowRequest = (id: string, request: () => Promise<unknown>, fallback: string): void => {
        setBusyIds((s) => new Set(s).add(id));
        setNotice(null);
        request()
            .then(list.reload, (e: unknown) => setNotice({ variant: 'danger', text: `Ошибка: ${errorText(e, fallback)}` }))
            .finally(() => setBusyIds((s) => {
                const next = new Set(s);
                next.delete(id);

                return next;
            }));
    };

    const createFrom = (id: string, confirmed: boolean): Promise<void> => api.createFrom(id, confirmed).then((result) => {
        if (result.needs_confirmation) {
            setDialog({ kind: 'createFrom', id, warning: result.warning_message ?? '' });

            return;
        }
        if (result.redirect !== undefined) {
            window.open(result.redirect, '_blank');
        } else if (result.success) {
            setNotice({ variant: 'success', text: result.flash ?? 'Документ ОПиУ создан.' });
        }
        list.reload();
    });

    const onRowAction = (action: RowAction, row: TransactionRow): void => {
        setNotice(null);
        switch (action) {
            case 'accept':
                rowRequest(row.id, () => api.acceptSuggestion(row.ai_suggestion?.id ?? '').then(({ outcome }) => setNotice(outcome === 'accepted'
                    ? { variant: 'success', text: 'Статья из подсказки ИИ проставлена.' }
                    : { variant: 'warning', text: 'Подсказка устарела: у операции уже есть статья или статья недоступна.' })), 'не удалось принять подсказку.');
                break;
            case 'dismiss':
                rowRequest(row.id, () => api.dismissSuggestion(row.ai_suggestion?.id ?? ''), 'не удалось отклонить подсказку.');
                break;
            case 'createFrom':
                if (creating.current) {
                    break;
                }
                creating.current = true;
                rowRequest(row.id, () => createFrom(row.id, false).finally(() => {
                    creating.current = false;
                }), 'не удалось выполнить запрос.');
                break;
            case 'autoRule':
                setDialog({ kind: 'autoRule', id: row.id });
                break;
            case 'delete':
                setDialog({ kind: 'delete', row });
                break;
        }
    };

    const closeDialog = (): void => setDialog(null);

    return (
        <div ref={rootRef}>
            <TransactionsView
                balance={balance}
                balanceUnavailable={unavailable}
                canWrite={props.canWrite}
                reviewOverdueLabel={props.reviewOverdueLabel}
                notice={notice}
                onNoticeClose={() => setNotice(null)}
                search={toSearch(list.filters, 1)}
                rowSearch={pageKey}
                filterBar={{
                    filters: list.filters,
                    accounts: props.accounts,
                    categories: props.categories,
                    currencies: props.currencies,
                    counterparties: props.counterparties,
                    counterpartyName: list.filters.counterpartyId ? counterpartyName(list.filters.counterpartyId) : null,
                    onChange: setFilters,
                    onCounterpartyPicked: (item) => setPicked((p) => [item, ...p]),
                    hrefFor: (filters) => list.hrefFor(filters),
                    unallocatedTotal: list.data?.unallocated_total ?? 0,
                }}
                applied={appliedChips(list.filters, { accounts: props.accounts, categories: props.categories, counterpartyName }).map((chip) => {
                    const next = without(list.filters, chip.keys);

                    return { label: chip.label, href: list.hrefFor(next), onRemove: () => setFilters(next) };
                })}
                resetHref={list.hrefFor({})}
                onResetAll={() => setFilters({})}
                hasFilters={Object.keys(list.filters).some((key) => key !== 'sort' && key !== 'dir')}
                data={list.data}
                loading={list.loading}
                error={list.error}
                invalidFilters={list.invalidFilters}
                onRetry={list.reload}
                page={list.page}
                pageHref={(page) => list.hrefFor(list.filters, page)}
                onPage={(page) => {
                    list.setPage(page);
                    rootRef.current?.scrollIntoView({ block: 'start' });
                }}
                assignment={{
                    tree, targets, allFound: Boolean(all), foundCount: found?.total,
                    busy: actions.busy || busyIds.size > 0 || list.loading,
                    projectPairs: props.projectPairs, counterparties: props.counterparties,
                    assign: actions.assign, chooseCategory,
                    selectFound: () => {
                        if (found?.items) setSelection({ data: list.data, ids: new Set(found.items.map((row) => row.id)), all: found.items });
                    },
                }}
                selected={selected}
                onSelect={(id, checked) => {
                    const next = new Set(pageRows.filter((row) => selected.has(row.id)).map((row) => row.id));
                    if (checked) {
                        next.add(id);
                    } else {
                        next.delete(id);
                    }
                    select(next);
                }}
                onSelectAll={(checked) => select(new Set(checked ? (list.data?.items ?? []).filter((r) => r.transfer_id === null).map((r) => r.id) : []))}
                onBulkDelete={() => setDialog({ kind: 'bulkDelete', ids: (all ? eligible(all, 'delete') : targets).map((row) => row.id) })}
                busyIds={busyIds}
                onRowAction={onRowAction}
            />

            {dialog?.kind === 'category' && (
                <ConfirmCategory label={dialog.label} rows={dialog.rows} onClose={closeDialog} onAssign={(rows) => {
                    closeDialog();
                    actions.assign('category', dialog.id, dialog.label, eligible(rows));
                }} />
            )}
            {dialog?.kind === 'delete' && (
                <ConfirmDialog
                    title="Удалить операцию?"
                    text="Операция будет перемещена во вкладку «Удалённые». При необходимости её можно восстановить."
                    confirmLabel="Удалить"
                    confirmClass="btn-danger"
                    onConfirm={() => actions.remove([dialog.row.id])}
                    onClose={closeDialog}
                />
            )}
            {dialog?.kind === 'bulkDelete' && (
                <ConfirmDialog
                    icon
                    title="Удалить выбранные транзакции?"
                    text={`Выбрано транзакций: ${dialog.ids.length}. Транзакции будут перемещены во вкладку «Удалённые». При необходимости их можно восстановить.`}
                    confirmLabel="Удалить"
                    confirmClass="btn-danger"
                    onConfirm={() => actions.remove(dialog.ids)}
                    onClose={closeDialog}
                />
            )}
            {dialog?.kind === 'createFrom' && (
                <ConfirmDialog
                    icon
                    title="Создание без маппинга категории ОПиУ"
                    text={dialog.warning}
                    confirmLabel="Продолжить"
                    confirmClass="btn-warning"
                    onConfirm={() => createFrom(dialog.id, true)}
                    onClose={closeDialog}
                />
            )}
            {dialog?.kind === 'autoRule' && <AutoRuleDialog transactionId={dialog.id} canWrite={props.canWrite} api={api} onChanged={list.reload} onClose={closeDialog} />}
        </div>
    );
}

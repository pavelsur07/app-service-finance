import { useEffect, useMemo, useRef, useState } from 'react';
import { ApiError } from '@/api/client';
import type { PickerItem } from '@/react/shared/filters/ListPicker';
import { appliedChips, toSearch, withFilter, without } from './filters';
import type { Filters } from './filters';
import { AutoRuleDialog, ConfirmDialog, MoreFiltersPanel } from './TransactionDialogs';
import { TransactionsView } from './TransactionsView';
import type { RowAction } from './TransactionsView';
import { cashApi } from './transactions.api';
import type { Notice, TransactionRow, TransactionsPageProps } from './transactions.types';
import { useTransactions } from './useTransactions';

type Dialog =
    | { kind: 'delete'; row: TransactionRow }
    | { kind: 'bulkDelete'; ids: string[] }
    | { kind: 'autoRule'; row: TransactionRow }
    | { kind: 'createFrom'; id: string; warning: string }
    | { kind: 'moreFilters' };

const errorText = (e: unknown, fallback: string): string => (e instanceof ApiError && e.status !== 0 ? e.message : fallback);

/** Остров «Операции ДДС»: состояние в адресе, действия через `/api/cash/*`, после изменения — перечитать страницу. */
export function TransactionsWidget(props: TransactionsPageProps): JSX.Element {
    const list = useTransactions();
    const api = useMemo(() => cashApi(props.csrfToken), [props.csrfToken]);
    const rootRef = useRef<HTMLDivElement>(null);
    const [dialog, setDialog] = useState<Dialog | null>(null);
    const [notice, setNotice] = useState<Notice | null>(null);
    const [busyIds, setBusyIds] = useState<ReadonlySet<string>>(new Set());
    // Выбор принадлежит загруженному ответу: новая страница, фильтр или перечитывание его сбрасывают,
    // а пока идёт загрузка, на экране чужие для нового адреса строки — выбора нет.
    const [selection, setSelection] = useState<{ data: unknown; ids: ReadonlySet<string> }>({ data: null, ids: new Set() });
    const selected = selection.data === list.data && !list.loading ? selection.ids : new Set<string>();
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
                setDialog({ kind: 'autoRule', row });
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
                    onMoreFilters: () => setDialog({ kind: 'moreFilters' }),
                }}
                applied={appliedChips(list.filters, { accounts: props.accounts, categories: props.categories, counterpartyName }).map((chip) => {
                    const next = without(list.filters, chip.keys);

                    return { label: chip.label, href: list.hrefFor(next), onRemove: () => setFilters(next) };
                })}
                resetHref={list.hrefFor({})}
                onResetAll={() => setFilters({})}
                hasFilters={Object.keys(list.filters).length > 0}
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
                selected={selected}
                onSelect={(id, checked) => {
                    const next = new Set(selected);
                    if (checked) {
                        next.add(id);
                    } else {
                        next.delete(id);
                    }
                    select(next);
                }}
                onSelectAll={(checked) => select(new Set(checked ? (list.data?.items ?? []).filter((r) => r.transfer_id === null).map((r) => r.id) : []))}
                onBulkDelete={() => setDialog({ kind: 'bulkDelete', ids: [...selected] })}
                busyIds={busyIds}
                onRowAction={onRowAction}
            />

            {dialog?.kind === 'delete' && (
                <ConfirmDialog
                    title="Удалить операцию?"
                    text="Операция будет перемещена во вкладку «Удалённые». При необходимости её можно восстановить."
                    confirmLabel="Удалить"
                    confirmClass="btn-danger"
                    onConfirm={() => api.remove(dialog.row.id).then(() => {
                        setNotice({ variant: 'success', text: 'Транзакция удалена' });
                        list.reload();
                    })}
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
                    onConfirm={() => api.bulkRemove(dialog.ids).then(({ deleted }) => {
                        setNotice({ variant: 'success', text: `Удалено транзакций: ${deleted}.` });
                        list.reload();
                    })}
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
            {dialog?.kind === 'autoRule' && <AutoRuleDialog transactionId={dialog.row.id} aiSuggestion={dialog.row.ai_suggestion} canWrite={props.canWrite} api={api} onChanged={list.reload} onClose={closeDialog} />}
            {dialog?.kind === 'moreFilters' && (
                <MoreFiltersPanel
                    filters={list.filters}
                    currencies={props.currencies}
                    onApply={(patch) => {
                        closeDialog();
                        setFilters(withFilter(list.filters, patch));
                    }}
                    onClose={closeDialog}
                />
            )}
        </div>
    );
}

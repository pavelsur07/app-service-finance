import type { ReactNode } from 'react';
import { AppliedFilters } from '@/react/shared/filters/AppliedFilters';
import type { AppliedFiltersProps } from '@/react/shared/filters/AppliedFilters';
import { NoticeBar } from '@/react/shared/ui/Notice';
import type { Notice } from '@/react/shared/ui/Notice';
import { Pagination } from '@/react/shared/ui/Pagination';
import { navClick } from '@/react/shared/lib/navClick';
import { pluralRu } from '@/react/shared/format/plural';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { ROUTES as RULES } from '../auto-rules/common/routes';
import { TABS, tabCounts, totalsOf, totalsText } from './queue';
import type { QueueState, Selection } from './queue';
import { QueueGroups } from './QueueGroups';
import type { QueueGroupsProps } from './QueueGroups';
import { QueueRows } from './QueueRows';
import type { Batch, QueuePage } from './queue.types';
import styles from './Assignment.module.css';

export interface AssignmentQueueViewProps {
    state: QueueState;
    data: QueuePage | null;
    loading: boolean;
    error: string | null;
    invalid: boolean;
    canWrite: boolean;
    busy: boolean;
    /** Компанию сменили в другой вкладке: показывать и менять чужие данные нельзя. */
    foreign: boolean;
    applied: AppliedFiltersProps;
    registryHref: string;
    notice: Notice | null;
    onNoticeClose: () => void;
    last: Batch | null;
    onUndo: () => void;
    onLastClose: () => void;
    selection: Selection;
    onClear: () => void;
    rows: Omit<QueueGroupsProps, 'groups' | 'canWrite' | 'selection' | 'openFrom'>;
    /** Выбор статьи — справа на широком экране. */
    panel: ReactNode;
    onOpenPanel: () => void;
    hrefFor: (state: QueueState) => string;
    onNavigate: (state: QueueState) => void;
    onReload: () => void;
}

const sourceLine = (data: NonNullable<QueuePage['import']>): string => [
    `строк ${data.source_rows}`, `создано ${data.created}`, `уже были ${data.matched + data.duplicates}`,
    data.errors > 0 ? `ошибок ${data.errors}` : '', data.skipped > 0 ? `пропущено ${data.skipped}` : '', data.deleted_later > 0 ? `удалено позже ${data.deleted_later}` : '',
].filter(Boolean).join(' · ');

/** Экран «Разнести операции», только пропсы. */
export function AssignmentQueueView(props: AssignmentQueueViewProps): JSX.Element {
    const { state, data, selection, canWrite, hrefFor, onNavigate } = props;
    const link = (next: QueueState): { href: string; onClick: ReturnType<typeof navClick> } => ({ href: hrefFor(next), onClick: navClick(() => onNavigate(next)) });
    const count = (status: string): number => data?.summary.statuses.find((item) => item.status === status)?.count ?? 0;
    const counts = data === null ? null : tabCounts(data.summary);
    const selected = `Выбрано ${selection.size}${selection.size > 0 ? ` · ${totalsText(totalsOf(selection.values()))}` : ''}`;
    // Пустой отбор — не «всё разнесено».
    const nothingFound = data !== null && data.summary.statuses.every((item) => item.count === 0);
    const emptyTitle = nothingFound ? 'По этому отбору операций нет' : data?.summary.open_count === 0 ? 'Все операции разнесены' : 'В этой вкладке пусто';
    const list = { ...props.rows, canWrite, selection, openFrom: data?.summary.open_from ?? null };

    return (
        <>
            <div className="vf-ops-head">
                <div className="vf-ops-head__title">
                    <nav aria-label="Путь">
                        <ol className="breadcrumb">
                            <li className="breadcrumb-item">Деньги</li>
                            <li className="breadcrumb-item"><a href={props.registryHref}>Операции ДДС</a></li>
                            <li className="breadcrumb-item active" aria-current="page">Разнести</li>
                        </ol>
                    </nav>
                    <h1>Разнести операции</h1>
                    <p className="vf-ops-head__lead">Выберите похожие операции и назначьте им статью. Остатки на счетах не меняются.</p>
                </div>
            </div>

            <NoticeBar notice={props.notice} onClose={props.onNoticeClose} />
            {!props.foreign && props.last !== null && !props.last.undone && canWrite && (
                <div className="alert alert-success alert-dismissible mb-3" role="status">
                    <span>Последнее назначение: «{props.last.category.name}» · {props.last.count} {pluralRu(props.last.count, ['операция', 'операции', 'операций'])} · {totalsText(props.last.totals)}</span>
                    <button type="button" className="btn btn-link vf-ops-undo" disabled={props.busy} onClick={props.onUndo}>Отменить</button>
                    {props.last.rule_id === null
                        ? <a className="btn btn-link vf-ops-undo" href={RULES.newRule({ fromBatch: props.last.id })}>Создать правило</a>
                        : <a className="btn btn-link vf-ops-undo" href={RULES.edit(props.last.rule_id)}>Открыть правило</a>}
                    <button type="button" className="btn-close" aria-label="Закрыть" onClick={props.onLastClose} />
                </div>
            )}

            {!props.foreign && props.last !== null && props.last.undone && props.last.rule_id !== null && canWrite && (
                <div className="alert alert-warning alert-dismissible mb-3" role="status">
                    <span>Назначение «{props.last.category.name}» отменено, но правило из него осталось.</span>
                    <a className="btn btn-link vf-ops-undo" href={RULES.edit(props.last.rule_id)}>Проверить или отключить</a>
                    <button type="button" className="btn-close" aria-label="Закрыть" onClick={props.onLastClose} />
                </div>
            )}

            {props.foreign ? (
                <div className="alert alert-danger" role="alert">Активна другая компания. <a href={props.registryHref}>Открыть её операции</a></div>
            ) : (
                <div className={canWrite ? styles.layout : undefined}>
                    <div className="card cashflow-ops vf-ops mb-4">
                        <div className="card-header">
                            <ul className="nav nav-tabs card-header-tabs">
                                {TABS.map((tab) => (
                                    <li key={tab.id} className="nav-item">
                                        <a className={tab.id === state.tab ? 'nav-link active' : 'nav-link'} aria-current={tab.id === state.tab ? 'page' : undefined} {...link({ ...state, tab: tab.id, page: 1 })}>
                                            {tab.label}{counts !== null && ` ${counts[tab.id]}`}
                                        </a>
                                    </li>
                                ))}
                            </ul>
                        </div>
                        {data?.import && <div className={styles.note}>{data.import.file_name ?? 'Загрузка'}: {sourceLine(data.import)}{!data.import.finished && ' · загрузка ещё идёт'}</div>}
                        <AppliedFilters {...props.applied} />
                        <div className="vf-ops-bar" role="status">
                            {data === null ? 'Загрузка…' : `Со статьёй ${count('assigned')} · Без статьи ${data.summary.open_count} · Переводы ${count('transfer')}`}
                            {data !== null && data.summary.processing > 0 && (
                                <span>ИИ подбирает статьи: {data.summary.processing} <button type="button" className="btn btn-sm" onClick={props.onReload}>Обновить</button></span>
                            )}
                            {data !== null && count('locked') > 0 && data.summary.open_from !== null && <span>Открытый период — с {formatDateRu(data.summary.open_from)}</span>}
                            <span className="btn-group ms-auto" role="group" aria-label="Вид списка">
                                {([['groups', 'Группы'], ['rows', 'Операции']] as const).map(([view, label]) => (
                                    <a key={view} className={state.view === view ? 'btn btn-sm active' : 'btn btn-sm'} aria-current={state.view === view ? 'true' : undefined} {...link({ ...state, view, page: 1 })}>{label}</a>
                                ))}
                            </span>
                        </div>

                        {props.error !== null && (
                            <div className="alert alert-danger m-3 d-flex align-items-center justify-content-between gap-2" role="alert">
                                <span>{props.error}</span>
                                {props.invalid
                                    ? <a href={props.applied.resetHref} className="btn btn-sm" onClick={navClick(props.applied.onResetAll)}>Сбросить фильтры</a>
                                    : <button type="button" className="btn btn-sm" onClick={props.onReload}>Повторить</button>}
                            </div>
                        )}
                        {data !== null && data.total === 0 && !props.loading && (
                            <div className="vf-ops-empty">
                                <div className="vf-ops-empty__title">{emptyTitle}</div>
                                {nothingFound && data.import !== null && data.import.created > 0 && <div className="vf-ops-empty__hint">У старых загрузок связь с операциями не сохранена — найдите их в списке по счёту и дате.</div>}
                                {counts !== null && counts.unavailable > 0 && <div className="vf-ops-empty__hint">Недоступны для назначения: {counts.unavailable}</div>}
                                {data.summary.open_count === 0
                                    ? <a href={nothingFound ? props.registryHref.split('?')[0] : props.registryHref} className="btn btn-sm">К операциям ДДС</a>
                                    : <a className="btn btn-sm" {...link({ ...state, tab: 'open', page: 1 })}>Показать все без статьи</a>}
                            </div>
                        )}
                        {data !== null && (
                            <div
                                className={props.loading ? 'opacity-50' : undefined}
                                aria-busy={props.loading}
                                // Пока грузятся новые строки, прежние недоступны (`inert` нет в типах React 18).
                                ref={(el) => el?.toggleAttribute('inert', props.loading || props.busy)}
                            >
                                {data.groups.length > 0 ? <QueueGroups {...list} groups={data.groups} /> : <QueueRows {...list} rows={data.rows} />}
                            </div>
                        )}
                        {data !== null && data.total > 0 && (
                            <div className="card-footer d-flex align-items-center">
                                <Pagination page={state.page} perPage={data.limit} total={data.total} hrefFor={(page) => hrefFor({ ...state, page })} onPage={(page) => onNavigate({ ...state, page })} />
                            </div>
                        )}
                    </div>

                    {canWrite && (
                        <aside className={`card ${styles.panel}`} aria-label="Статья">
                            <div className={styles.panelHead} aria-live="polite">
                                <div>{selected}</div>
                                {selection.size > 0
                                    ? <button type="button" className="btn btn-link btn-sm p-0" onClick={props.onClear}>Снять выбор</button>
                                    : <div className={styles.sub}>Отметьте операции, затем выберите статью</div>}
                            </div>
                            {props.panel}
                        </aside>
                    )}
                    {canWrite && selection.size > 0 && (
                        <div className={styles.bottom}>
                            <span>{selected}</span>
                            <span className="btn-list">
                                <button type="button" className="btn btn-sm" onClick={props.onClear}>Снять</button>
                                <button type="button" className="btn btn-sm btn-primary" disabled={props.busy} onClick={props.onOpenPanel}>Выбрать статью</button>
                            </span>
                        </div>
                    )}
                </div>
            )}
        </>
    );
}

import { useMemo } from 'react';
import { treeFromFlat } from '@/dds_tree_rows.js';
import { AppliedFilters } from '@/react/shared/filters/AppliedFilters';
import type { AppliedFilter } from '@/react/shared/filters/AppliedFilters';
import { CategoryTreePicker } from '@/react/shared/filters/CategoryTreePicker';
import { FilterPill } from '@/react/shared/filters/FilterPill';
import { ListPicker } from '@/react/shared/filters/ListPicker';
import { SearchBox } from '@/react/shared/filters/SearchBox';
import { clip } from '@/react/shared/format/clip';
import { navClick } from '@/react/shared/lib/navClick';
import { PeriodFilter } from '@/react/shared/period/PeriodFilter';
import { DropdownMenu } from '@/react/shared/ui/DropdownMenu';
import { Pagination } from '@/react/shared/ui/Pagination';
import { TableSkeleton } from '@/react/shared/ui/Skeleton';
import type { RuleList, RuleListItem } from '../common/autoRules.api';
import { periodText } from '../common/format';
import { LoadState } from '../common/LoadState';
import { NoticeBar } from '@/react/shared/ui/Notice';
import type { Notice } from '@/react/shared/ui/Notice';
import { PageHeader } from '../common/PageHeader';
import { ROUTES } from '../common/routes';
import type { Resource } from '@/react/shared/lib/useResource';
import type { CategoryRef } from '../types';
import type { ListParams, Option } from './filters';

/** Шапка таблицы до ответа: показатели списка — «Назначено», «Исправлено», «Конфликты». */
const SKELETON_COLUMNS = ['Правило', 'Назначает', 'Назначено', 'Исправлено', 'Конфликты', 'Приоритет', ''] as const;

export interface AutoRulesListViewProps {
    canWrite: boolean;
    notice: Notice | null;
    onNoticeClose: () => void;
    params: ListParams;
    /** Период показателей: из адреса, иначе применённый сервером (с 1-го числа по сегодня). */
    period: { from: string; to: string };
    categories: readonly CategoryRef[];
    options: RuleList['options'] | null;
    onFilters: (patch: ListParams) => void;
    applied: AppliedFilter[];
    resetHref: string;
    onResetAll: () => void;
    showAllHref: string;
    onShowAll: () => void;
    resource: Resource<RuleList>;
    pageHref: (page: number) => string;
    onPage: (page: number) => void;
    onDisable: (rule: RuleListItem) => void;
    onDelete: (rule: RuleListItem) => void;
}

const items = (options: readonly Option[]): { id: string; label: string }[] => options.map((o) => ({ id: o.value, label: o.label }));

/** Экран списка автоправил (бывший `index.html.twig`), только пропсы. */
export function AutoRulesListView(props: AutoRulesListViewProps): JSX.Element {
    const { period } = props;
    const data = props.resource.data;

    return (
        <>
            <PageHeader
                title="Автоправила ДДС"
                actions={
                    <div className="btn-list">
                        <a className="btn btn-outline-secondary" href={ROUTES.companyQuality(period)}>Качество</a>
                        <a className="btn btn-outline-secondary" href={ROUTES.aliases()}>Продавцы в выписках</a>
                        <a className="btn btn-outline-primary" href={ROUTES.candidates()}>Кандидаты правил</a>
                        {props.canWrite && <a className="btn btn-success" href={ROUTES.newRule()}>+ Добавить</a>}
                    </div>
                }
            />
            <div className="container-xl mt-3">
                <NoticeBar notice={props.notice} onClose={props.onNoticeClose} />
                <p className="text-secondary">
                    Назначения за {periodText(data?.filters.from ?? period.from, data?.filters.to ?? period.to)} и последующие ручные исправления.
                    {data?.observation_note && <> {data.observation_note}</>}
                </p>
                <div className="card auto-rule-list">
                    <FilterBar {...props} />
                    <AppliedFilters items={props.applied} resetHref={props.resetHref} onResetAll={props.onResetAll} />
                    <LoadState
                        resource={props.resource}
                        resetHref={ROUTES.index()}
                        skeleton={<TableSkeleton label="Загружаю правила" columns={SKELETON_COLUMNS} />}
                    >
                        {(list) => <RulesTable {...props} list={list} />}
                    </LoadState>
                </div>
            </div>
        </>
    );
}

function FilterBar(props: AutoRulesListViewProps): JSX.Element {
    const { params, options, onFilters } = props;
    const categoryTree = useMemo(() => treeFromFlat(props.categories), [props.categories]);
    const category = props.categories.find((c) => c.id === params.category);
    const statusOptions = options?.status ?? [];
    const activeLabel = statusOptions.find((o) => o.value === 'active')?.label ?? 'Активные';
    const statusLabel = statusOptions.find((o) => o.value === (params.status ?? 'active'))?.label ?? activeLabel;
    const action = options?.action.find((o) => o.value === params.action);
    const operationType = options?.operation_type.find((o) => o.value === params.operationType);

    return (
        <div className="vf-ops-filterbar d-print-none">
            <div className="vf-ops-filterbar__row">
                <SearchBox key={params.q ?? ''} value={params.q ?? ''} placeholder="Название, контрагент, условие" ariaLabel="Поиск правил" onSubmit={(q) => onFilters({ q })} />
                <span className="vf-ops-label">Статистика</span>
                <PeriodFilter from={props.period.from} to={props.period.to} onChange={(from, to) => onFilters({ from, to })} />
            </div>
            <div className="vf-ops-filterbar__row vf-ops-filterbar__row--pills">
                <span className="vf-ops-label">Фильтры</span>

                <FilterPill label={`Статус: ${statusLabel}`} active={params.status !== undefined && params.status !== 'active'} dialogLabel="Фильтр по статусу" popClassName="vf-ops-pop--sm">
                    {(close) => (
                        <ListPicker
                            // «Активные» — без параметра: так статус по умолчанию.
                            items={items(statusOptions.filter((o) => o.value !== 'active'))}
                            selectedId={params.status === 'active' ? '' : params.status ?? ''}
                            allLabel={activeLabel}
                            onSelect={(item) => { close(); onFilters({ status: item?.id ?? '' }); }}
                        />
                    )}
                </FilterPill>

                <FilterPill label={category ? `Статья: ${clip(category.name)}` : 'Статья ДДС'} active={category !== undefined} dialogLabel="Фильтр по статье ДДС">
                    {(close) => (
                        <CategoryTreePicker
                            tree={categoryTree}
                            selectedId={params.category ?? ''}
                            allLabel="Все статьи"
                            placeholder="Название статьи"
                            // Группа — со вложенными статьями (includeChildren), как в прежнем фильтре.
                            onSelect={(picked) => { close(); onFilters({ category: picked?.id ?? '', includeChildren: picked?.group ? '1' : '' }); }}
                        />
                    )}
                </FilterPill>

                <FilterPill label={action ? `Действие: ${clip(action.label)}` : 'Действие'} active={action !== undefined} dialogLabel="Фильтр по действию">
                    {(close) => (
                        <ListPicker items={items(options?.action ?? [])} selectedId={params.action ?? ''} allLabel="Все действия" onSelect={(item) => { close(); onFilters({ action: item?.id ?? '' }); }} />
                    )}
                </FilterPill>

                <FilterPill label={operationType ? `Тип операции: ${operationType.label}` : 'Тип операции'} active={operationType !== undefined} dialogLabel="Фильтр по типу операции" popClassName="vf-ops-pop--sm">
                    {(close) => (
                        <ListPicker items={items(options?.operation_type ?? [])} selectedId={params.operationType ?? ''} allLabel="Все типы" onSelect={(item) => { close(); onFilters({ operationType: item?.id ?? '' }); }} />
                    )}
                </FilterPill>
            </div>
        </div>
    );
}

interface RulesTableProps extends AutoRulesListViewProps {
    list: RuleList;
}

function RulesTable(props: RulesTableProps): JSX.Element {
    const { list } = props;
    const range = { from: list.filters.from, to: list.filters.to };

    return (
        <>
            <div className="card-body p-0">
                {/* Фиксированная раскладка: длинные названия переносятся внутри колонки. */}
                <table className="table table-vcenter card-table auto-rule-table">
                    <thead>
                        <tr>
                            <th className="auto-rule-table__rule">Правило</th>
                            <th className="auto-rule-table__assign">Назначает</th>
                            {list.metrics.map((metric) => <th key={metric.value} className="auto-rule-table__num" title={metric.label}>{metric.short_label}</th>)}
                            <th className="auto-rule-table__num" title="Приоритет">Приоритет</th>
                            <th className="auto-rule-table__menu"><span className="visually-hidden">Действия</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        {list.items.map((item) => (
                            <tr key={item.id} className={item.mode === 'disabled' ? 'text-muted' : undefined}>
                                <td>
                                    <div className="fw-semibold auto-rule-table__wrap auto-rule-table__name">{item.name}</div>
                                    <div className="small text-secondary auto-rule-table__wrap">
                                        {item.operation_type !== 'ANY' && <span className="badge bg-secondary-lt me-1">{item.operation_type_label}</span>}
                                        {item.conditions_text}
                                    </div>
                                    {item.category_issue && <div className="text-warning small auto-rule-table__wrap">{item.category_issue}</div>}
                                    {item.duplicate_conditions && <div className="text-warning small auto-rule-table__wrap">Повторяются условия. Проверьте влияние повторов на приоритет.</div>}
                                    <span className={`badge ${item.mode === 'suggest' ? 'bg-blue-lt' : 'bg-secondary-lt'} mt-1`}>{item.mode_label}</span>
                                    {item.usage && <div className="small text-secondary auto-rule-table__wrap">{item.usage}</div>}
                                    {item.legacy_update && <span className="badge bg-warning-lt mt-1">legacy UPDATE</span>}
                                </td>
                                <td>
                                    <div className="auto-rule-table__wrap">{item.category?.name ?? '—'}</div>
                                    {item.counterparty && (
                                        <div className="small auto-rule-table__clamp" title={item.counterparty.name}>
                                            <i className="ti ti-building-store me-1" aria-hidden="true" />{item.counterparty.name}
                                        </div>
                                    )}
                                    {(item.project || item.responsibility_center) && (
                                        <div className="small text-secondary auto-rule-table__wrap">
                                            {[item.project && `Проект: ${item.project.name}`, item.responsibility_center && `ЦФО: ${item.responsibility_center.label}`].filter(Boolean).join(' · ')}
                                        </div>
                                    )}
                                </td>
                                {list.metrics.map((metric) => (
                                    <td key={metric.value} className="text-end u-tnum auto-rule-table__num">
                                        {item.revisions.map((counts) => (
                                            <div key={counts.revision} className="text-nowrap">
                                                <a href={ROUTES.quality(item.id, counts.revision, metric.value, range)} aria-label={`${metric.label}, версия ${counts.revision}`}>{counts[metric.value]}</a>
                                                {' '}<small className="text-secondary">вер. {counts.revision}</small>
                                            </div>
                                        ))}
                                    </td>
                                ))}
                                <td className="text-end u-tnum auto-rule-table__num">{item.priority}</td>
                                <td className="text-end">
                                    <RuleMenu item={item} canWrite={props.canWrite} onDisable={props.onDisable} onDelete={props.onDelete} />
                                </td>
                            </tr>
                        ))}
                        {list.items.length === 0 && (
                            // «Правил ещё нет» и «под фильтры ничего не подошло» — разные состояния.
                            <tr>
                                <td colSpan={4 + list.metrics.length} className="text-center text-muted">
                                    {list.has_any_rule ? (
                                        <>
                                            По заданным условиям ничего не найдено.{' '}
                                            {/* Именно «показать все», а не «сбросить»: сброс вернёт статус «активные». */}
                                            <a href={props.showAllHref} onClick={navClick(props.onShowAll)}>Показать все правила</a>
                                        </>
                                    ) : (
                                        <>
                                            Автоправил пока нет.
                                            {props.canWrite && <>{' '}<a href={ROUTES.newRule()}>Создать первое</a></>}
                                        </>
                                    )}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            <div className="card-footer">
                <Pagination page={list.page} perPage={list.limit} total={list.total} hrefFor={props.pageHref} onPage={props.onPage} />
            </div>
        </>
    );
}

interface RuleMenuProps {
    item: RuleListItem;
    canWrite: boolean;
    onDisable: (rule: RuleListItem) => void;
    onDelete: (rule: RuleListItem) => void;
}

function RuleMenu({ item, canWrite, onDisable, onDelete }: RuleMenuProps): JSX.Element {
    const dots = (
        <svg xmlns="http://www.w3.org/2000/svg" className="icon" viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" strokeWidth="2" aria-hidden="true">
            <path stroke="none" d="M0 0h24v24H0z" />
            <circle cx="5" cy="12" r="1" />
            <circle cx="12" cy="12" r="1" />
            <circle cx="19" cy="12" r="1" />
        </svg>
    );

    return (
        <DropdownMenu label={dots} buttonClassName="btn btn-link p-0 text-muted" ariaLabel="Действия">
            {(close) => (
                <>
                    <a className="dropdown-item" role="menuitem" href={ROUTES.check(item.id)}><i className="ti ti-list-search me-2" aria-hidden="true" /> Проверка</a>
                    <a className="dropdown-item" role="menuitem" href={ROUTES.edit(item.id)}><i className="ti ti-pencil me-2" aria-hidden="true" /> Редактирование</a>
                    {canWrite && (
                        <>
                            {item.mode !== 'disabled' ? (
                                <button type="button" className="dropdown-item" role="menuitem" onClick={() => { close(); onDisable(item); }}>
                                    <i className="ti ti-ban me-2" aria-hidden="true" /> Отключить
                                </button>
                            ) : (
                                <a className="dropdown-item" role="menuitem" href={ROUTES.edit(item.id)}><i className="ti ti-player-play me-2" aria-hidden="true" /> Проверить и включить</a>
                            )}
                            <div className="dropdown-divider" />
                            <button type="button" className="dropdown-item text-danger" role="menuitem" onClick={() => { close(); onDelete(item); }}>
                                <i className="ti ti-trash me-2" aria-hidden="true" /> Удалить
                            </button>
                        </>
                    )}
                </>
            )}
        </DropdownMenu>
    );
}

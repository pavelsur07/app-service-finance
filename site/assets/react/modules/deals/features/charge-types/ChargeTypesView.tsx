import { AppliedFilters } from '@/react/shared/filters/AppliedFilters';
import { FilterPill } from '@/react/shared/filters/FilterPill';
import { ListPicker } from '@/react/shared/filters/ListPicker';
import { formatDecimal } from '@/react/shared/format/amount';
import { pluralRu } from '@/react/shared/format/plural';
import { navClick } from '@/react/shared/lib/navClick';
import { DropdownMenu } from '@/react/shared/ui/DropdownMenu';
import { Pagination } from '@/react/shared/ui/Pagination';
import { ROUTES } from './chargeTypes.api';
import type { ChargeType, ChargeTypePage, Notice } from './chargeTypes.types';
import { ACTIVITY_OPTIONS, activityLabel } from './filters';

export interface ChargeTypesViewProps {
    canWrite: boolean;
    notice: Notice | null;
    onNoticeClose: () => void;
    isActive: string;
    onFilter: (isActive: string) => void;
    resetHref: string;
    data: ChargeTypePage | null;
    /** Список перечитывается или тип меняется: таблица недоступна. */
    busy: boolean;
    error: string | null;
    invalidFilter: boolean;
    /** `null` — повтор не поможет (нет доступа). */
    onRetry: (() => void) | null;
    expenses?: { id: string; name: string }[];
    mappings: Record<string, string>;
    onCategory: (item: ChargeType, id: string) => void;
    onToggle: (item: ChargeType) => void;
    page: number;
    pageHref: (page: number) => string;
    onPage: (page: number) => void;
}

/** Экран «Типы расходов» по образцу «Операций ДДС», только пропсы. */
export function ChargeTypesView(props: ChargeTypesViewProps): JSX.Element {
    const { canWrite, data, isActive, notice } = props;
    const items = data?.items ?? [];
    const total = data?.total ?? 0;
    const reset = (): void => props.onFilter('');
    const applied = isActive === '' ? [] : [{ label: `Статус: ${activityLabel(isActive)}`, href: props.resetHref, onRemove: reset }];

    return (
        <>
            <div className="vf-ops-head">
                <div className="vf-ops-head__title">
                    <nav aria-label="Путь">
                        <ol className="breadcrumb">
                            <li className="breadcrumb-item">Сделки</li>
                            <li className="breadcrumb-item active" aria-current="page">Типы расходов</li>
                        </ol>
                    </nav>
                    <h1>Типы расходов</h1>
                    <p className="vf-ops-head__lead">Справочник прямых расходов сделки. Отключённый тип нельзя выбрать в новых расходах.</p>
                </div>
                {canWrite && (
                    <div className="btn-list d-print-none">
                        <a href={ROUTES.new} className="btn btn-primary">
                            <i className="ti ti-plus me-1" aria-hidden="true" />
                            Создать
                        </a>
                    </div>
                )}
            </div>

            {notice !== null && (
                <div className={`alert alert-${notice.variant} alert-dismissible mb-3`} role={notice.variant === 'danger' ? 'alert' : 'status'}>
                    <span>{notice.text}</span>
                    <button type="button" className="btn-close" aria-label="Закрыть" onClick={props.onNoticeClose} />
                </div>
            )}

            <div className="card cashflow-ops vf-ops mb-4">
                <div className="vf-ops-filterbar d-print-none">
                    <div className="vf-ops-filterbar__row">
                        <FilterPill label={isActive === '' ? 'Статус' : `Статус: ${activityLabel(isActive)}`} active={isActive !== ''} dialogLabel="Фильтр: статус" popClassName="vf-ops-pop--sm">
                            {(close) => (
                                <ListPicker items={ACTIVITY_OPTIONS} selectedId={isActive} allLabel="Все" onSelect={(item) => { close(); props.onFilter(item?.id ?? ''); }} />
                            )}
                        </FilterPill>
                    </div>
                </div>
                <AppliedFilters items={applied} resetHref={props.resetHref} onResetAll={reset} />

                <div className="vf-ops-bar" role="status" aria-live="polite">
                    {data === null ? <>&nbsp;</> : `Найдено ${formatDecimal(String(total), 0)} ${pluralRu(total, ['тип', 'типа', 'типов'])}`}
                </div>

                {props.error !== null && (
                    <div className="alert alert-danger m-3 d-flex align-items-center justify-content-between gap-2" role="alert">
                        <span>{props.error}</span>
                        {props.invalidFilter
                            ? <a href={props.resetHref} className="btn btn-sm" onClick={navClick(reset)}>Сбросить фильтр</a>
                            : props.onRetry !== null && <button type="button" className="btn btn-sm" onClick={props.onRetry}>Повторить</button>}
                    </div>
                )}

                {data === null && props.error === null && <div className="vf-ops-empty" role="status">Загрузка…</div>}

                {data !== null && total === 0 && !props.busy && (isActive !== '' ? (
                    <div className="vf-ops-empty">
                        <div className="vf-ops-empty__title">Типы расходов не найдены</div>
                        <a href={props.resetHref} className="btn btn-sm" onClick={navClick(reset)}>Сбросить фильтр</a>
                    </div>
                ) : (
                    <div className="vf-ops-empty">
                        <div className="vf-ops-empty__title">Типов расходов пока нет</div>
                        <div className="vf-ops-empty__hint">Например, «Доставка» или «Упаковка»: по ним расходы попадают в сделку.</div>
                        {canWrite && <a href={ROUTES.new} className="btn btn-primary">Создать тип расходов</a>}
                    </div>
                ))}

                {items.length > 0 && (
                    <div
                        className={props.busy ? 'table-responsive opacity-50' : 'table-responsive'}
                        aria-busy={props.busy}
                        // Пока список меняется, строки недоступны ни мышью, ни с клавиатуры (`inert` нет в типах React 18).
                        ref={(el) => el?.toggleAttribute('inert', props.busy)}
                    >
                        <table className="table card-table table-vcenter vf-ops-table">
                            <thead className="sticky-top">
                                <tr>
                                    <th>Название</th>
                                    <th>Код</th>
                                    <th>Статус</th>
                                    {canWrite && <th><span className="visually-hidden">Действия</span></th>}
                                </tr>
                            </thead>
                            <tbody>
                                {items.map((item) => (
                                    <tr key={item.id} data-charge-type={item.id}>
                                        <td>{canWrite ? <a href={ROUTES.edit(item.id)}>{item.name}</a> : item.name}
                                            {canWrite && props.expenses && <label className="d-block mt-2">
                                                <span className="form-label">Статья ОПиУ по умолчанию</span>
                                                <select className="form-select form-select-sm" disabled={props.busy}
                                                    value={props.mappings[item.id] ?? ''} onChange={event => props.onCategory(item, event.target.value)}>
                                                    <option value="">Выбирать при проведении</option>
                                                    {props.mappings[item.id] && !props.expenses.some(c => c.id === props.mappings[item.id]) &&
                                                        <option disabled value={props.mappings[item.id]}>Статья недоступна</option>}
                                                    {props.expenses.map(c => <option key={c.id} value={c.id}>{c.name}</option>)}
                                                </select>
                                            </label>}
                                        </td>
                                        <td>{item.code}</td>
                                        <td><span className={`badge vf-status ${item.is_active ? 'bg-green-lt' : 'bg-secondary-lt'}`}>{item.is_active ? 'Активен' : 'Неактивен'}</span></td>
                                        {canWrite && <td className="text-end"><RowMenu item={item} onToggle={props.onToggle} /></td>}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}

                {data !== null && total > 0 && (
                    <div className="card-footer d-flex align-items-center">
                        <Pagination page={props.page} perPage={data.limit} total={total} hrefFor={props.pageHref} onPage={props.onPage} />
                    </div>
                )}
            </div>
        </>
    );
}

interface RowMenuProps {
    item: ChargeType;
    onToggle: (item: ChargeType) => void;
}

function RowMenu({ item, onToggle }: RowMenuProps): JSX.Element {
    return (
        <DropdownMenu label={<i className="ti ti-dots" aria-hidden="true" />} buttonClassName="btn btn-ghost-secondary btn-icon vf-ops-icon" ariaLabel={`Действия: ${item.name}`}>
            {(close) => (
                <>
                    <a className="dropdown-item" role="menuitem" href={ROUTES.edit(item.id)}>
                        <i className="ti ti-pencil me-2" aria-hidden="true" />Изменить
                    </a>
                    <button type="button" className="dropdown-item" role="menuitem" onClick={() => { close(); onToggle(item); }}>
                        <i className={`ti ${item.is_active ? 'ti-ban' : 'ti-player-play'} me-2`} aria-hidden="true" />{item.is_active ? 'Отключить' : 'Включить'}
                    </button>
                </>
            )}
        </DropdownMenu>
    );
}

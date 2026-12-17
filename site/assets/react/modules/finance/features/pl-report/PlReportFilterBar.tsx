import { useEffect, useState } from 'react';
import type { ReactNode } from 'react';
import { cn } from '@/react/shared/lib/cn';
import { usePopover } from '@/react/shared/ui/usePopover';
import { formatDate, isFiltered, isMonth, toggleId, withMonthFrom, withMonthTo } from './filters';
import type { NamedRef, PeriodPreset, PlReportFilters } from './pl-report.types';

export interface PlReportFilterBarProps {
    filters: PlReportFilters;
    projects: readonly NamedRef[];
    centers: readonly NamedRef[];
    presets: readonly PeriodPreset[];
    onChange: (patch: Partial<PlReportFilters>) => void;
}

/** Панель фильтров отчёта — классы `.pl-preview-*`, общие с Twig-отчётом ДДС (styles/pages/pl-filter-controls.css). */
export function PlReportFilterBar({ filters, projects, centers, presets, onChange }: PlReportFilterBarProps): JSX.Element {
    return (
        <div className="card card-body pl-preview-controls-card mb-3">
            <div className="pl-preview-controls-row">
                <Dropdown buttonClassName="pl-preview-period-button" icon="ti-calendar" label={`${formatDate(filters.from)} — ${formatDate(filters.to)}`}>
                    {(close) => (
                        <>
                            {presets.map((preset) => (
                                <button
                                    key={preset.label}
                                    className="pl-preview-preset"
                                    type="button"
                                    onClick={() => { close(); onChange({ from: preset.from, to: preset.to }); }}
                                >
                                    {preset.label}
                                </button>
                            ))}
                            <div className="pl-preview-month-range">
                                <MonthField id="pl-preview-month-from" label="С" value={filters.from.slice(0, 7)} onSelect={(month) => onChange(withMonthFrom(filters, month))} />
                                <MonthField id="pl-preview-month-to" label="По" value={filters.to.slice(0, 7)} onSelect={(month) => onChange(withMonthTo(filters, month))} />
                            </div>
                        </>
                    )}
                </Dropdown>

                <Segmented
                    label="Группировка"
                    ariaLabel="Группировка"
                    options={[{ value: 'month', label: 'Месяц' }, { value: 'quarter', label: 'Квартал' }]}
                    value={filters.grouping}
                    disabled={filters.layout === 'projects'}
                    onSelect={(grouping) => onChange({ grouping })}
                />
                <Segmented
                    label="Режим"
                    ariaLabel="Режим отображения"
                    options={[{ value: 'periods', label: 'По периодам' }, { value: 'projects', label: 'По проектам' }]}
                    value={filters.layout}
                    onSelect={(layout) => onChange({ layout })}
                />
            </div>

            <div className="pl-preview-filters-row">
                <span className="pl-preview-control-label">Фильтры:</span>
                <CheckList title="Проекты" icon="ti-briefcase" empty="Нет доступных проектов" items={projects} selected={filters.project_ids} onChange={(ids) => onChange({ project_ids: ids })} />
                <CheckList title="ЦФО" icon="ti-building-warehouse" empty="Нет доступных ЦФО" alignEnd items={centers} selected={filters.center_ids} onChange={(ids) => onChange({ center_ids: ids })} />

                <label className="pl-preview-meta-chip">
                    <input type="checkbox" checked={filters.show_meta} onChange={(event) => onChange({ show_meta: event.target.checked })} />
                    <span className={cn('pl-preview-filter-chip', filters.show_meta && 'is-active')}>
                        <i className="ti ti-code" aria-hidden="true" />
                        Код и тип
                    </span>
                </label>

                {isFiltered(filters) && (
                    <button type="button" className="pl-preview-reset" onClick={() => onChange({ project_ids: null, center_ids: null, show_meta: false })}>
                        <i className="ti ti-x" aria-hidden="true" />
                        Сбросить фильтры
                    </button>
                )}
            </div>
        </div>
    );
}

interface DropdownProps {
    buttonClassName: string;
    icon: string;
    label: string;
    alignEnd?: boolean;
    menuClassName?: string;
    children: (close: () => void) => ReactNode;
}

function Dropdown({ buttonClassName, icon, label, alignEnd = false, menuClassName, children }: DropdownProps): JSX.Element {
    const popover = usePopover();

    return (
        <div className={cn('pl-preview-dropdown', alignEnd && 'pl-preview-dropdown-align-end')} ref={popover.rootRef}>
            <button ref={popover.buttonRef} type="button" className={buttonClassName} aria-expanded={popover.open} onClick={popover.toggle}>
                <i className={cn('ti', icon)} aria-hidden="true" />
                <span>{label}</span>
                <i className="ti ti-chevron-down" aria-hidden="true" />
            </button>
            {popover.open && <div className={cn('pl-preview-dropdown-menu', menuClassName)}>{children(popover.close)}</div>}
        </div>
    );
}

interface MonthFieldProps {
    id: string;
    label: string;
    value: string;
    onSelect: (month: string) => void;
}

/** Черновик — чтобы недобранный с клавиатуры год не сбрасывал поле и не строил отчёт. */
function MonthField({ id, label, value, onSelect }: MonthFieldProps): JSX.Element {
    const [draft, setDraft] = useState(value);
    useEffect(() => setDraft(value), [value]);

    return (
        <div className="pl-preview-month-field">
            <label htmlFor={id}>{label}</label>
            <input
                className="form-control"
                id={id}
                type="month"
                value={draft}
                onChange={(event) => {
                    setDraft(event.target.value);
                    if (isMonth(event.target.value)) {
                        onSelect(event.target.value);
                    }
                }}
            />
        </div>
    );
}

interface SegmentedProps<T extends string> {
    label: string;
    ariaLabel: string;
    options: readonly { value: T; label: string }[];
    /** Может не совпасть ни с одной кнопкой: `day` и `week` открываются только ссылкой. */
    value: string;
    disabled?: boolean;
    onSelect: (value: T) => void;
}

function Segmented<T extends string>({ label, ariaLabel, options, value, disabled = false, onSelect }: SegmentedProps<T>): JSX.Element {
    return (
        <div className="pl-preview-control-group">
            <span className="pl-preview-control-label">{label}</span>
            <div className={cn('pl-preview-segmented', disabled && 'is-disabled')} role="group" aria-label={ariaLabel}>
                {options.map((option) => (
                    <button
                        key={option.value}
                        type="button"
                        className={option.value === value ? 'is-active' : undefined}
                        aria-pressed={option.value === value}
                        disabled={disabled}
                        onClick={() => onSelect(option.value)}
                    >
                        {option.label}
                    </button>
                ))}
            </div>
        </div>
    );
}

interface CheckListProps {
    title: string;
    icon: string;
    empty: string;
    alignEnd?: boolean;
    items: readonly NamedRef[];
    /** null — все. */
    selected: readonly string[] | null;
    onChange: (ids: string[] | null) => void;
}

/** Флажки применяются сразу, список остаётся открытым. */
function CheckList({ title, icon, empty, alignEnd, items, selected, onChange }: CheckListProps): JSX.Element {
    return (
        <Dropdown
            buttonClassName={cn('pl-preview-filter-chip', selected !== null && 'is-active')}
            icon={icon}
            label={`${title}: ${selected === null ? 'Все' : selected.length}`}
            alignEnd={alignEnd}
            menuClassName="pl-preview-filter-menu"
        >
            {() => items.length === 0 ? <div className="pl-preview-filter-menu-empty">{empty}</div> : (
                <>
                    {items.map((item) => (
                        <label key={item.id} className="pl-preview-filter-option">
                            <input type="checkbox" checked={selected === null || selected.includes(item.id)} onChange={() => onChange(toggleId(selected, item.id, items))} />
                            <span>{item.name}</span>
                        </label>
                    ))}
                    <div className="pl-preview-filter-menu-footer">
                        <button type="button" onClick={() => onChange(null)}>Выбрать все</button>
                    </div>
                </>
            )}
        </Dropdown>
    );
}

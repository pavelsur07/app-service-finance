import { PeriodFilter } from '@/react/shared/period/PeriodFilter';
import type { ReactNode } from 'react';
import { cn } from '@/react/shared/lib/cn';
import { usePopover } from '@/react/shared/ui/usePopover';
import { isFiltered, toggleId } from './filters';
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
        <div className="card card-body pl-preview-controls-card pl-report-controls mb-3">
            <div className="pl-preview-controls-row">
                <PeriodFilter mode="month-range" from={filters.from} to={filters.to} presets={presets} onChange={(from, to) => onChange({ from, to })} />

                <Segmented
                    label="Группировка"
                    options={[{ value: 'month', label: 'Месяц' }, { value: 'quarter', label: 'Квартал' }]}
                    value={filters.grouping}
                    disabled={filters.layout === 'projects'}
                    onSelect={(grouping) => onChange({ grouping })}
                />
                <Segmented
                    label="Режим отображения"
                    options={[{ value: 'periods', label: 'По периодам' }, { value: 'projects', label: 'По проектам' }]}
                    value={filters.layout}
                    onSelect={(layout) => onChange({ layout })}
                />

                {/* Парой: меню «ЦФО» выровнено по правому краю кнопки и первым в строке ушло бы за экран. */}
                <div className="pl-preview-control-group">
                    <CheckList title="Проекты" icon="ti-briefcase" empty="Нет доступных проектов" items={projects} selected={filters.project_ids} onChange={(ids) => onChange({ project_ids: ids })} />
                    <CheckList title="ЦФО" icon="ti-building-warehouse" empty="Нет доступных ЦФО" alignEnd items={centers} selected={filters.center_ids} onChange={(ids) => onChange({ center_ids: ids })} />
                </div>

                <label className="pl-preview-meta-chip">
                    <input type="checkbox" checked={filters.show_meta} onChange={(event) => onChange({ show_meta: event.target.checked })} />
                    <span className={cn('pl-preview-filter-chip', filters.show_meta && 'is-active')}>
                        <i className="ti ti-code" aria-hidden="true" />
                        Код и тип
                    </span>
                </label>

                {isFiltered(filters) && (
                    <button type="button" className="pl-preview-reset" title="Сбросить фильтры" onClick={() => onChange({ project_ids: null, center_ids: null, show_meta: false })}>
                        <i className="ti ti-x" aria-hidden="true" />
                        Сбросить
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

interface SegmentedProps<T extends string> {
    /** Подпись для экранного диктора: видимой в строке фильтров нет. */
    label: string;
    options: readonly { value: T; label: string }[];
    /** Может не совпасть ни с одной кнопкой: `day` и `week` открываются только ссылкой. */
    value: string;
    disabled?: boolean;
    onSelect: (value: T) => void;
}

function Segmented<T extends string>({ label, options, value, disabled = false, onSelect }: SegmentedProps<T>): JSX.Element {
    return (
        <div className={cn('pl-preview-segmented', disabled && 'is-disabled')} role="group" aria-label={label}>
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

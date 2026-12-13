import { useId } from 'react';
import { cn } from '@/react/shared/lib/cn';
import { usePopover } from '@/react/shared/ui/usePopover';
import type { Column } from './columns';

export interface ColumnPickerProps {
    /** Колонки вида по порядку. */
    columns: readonly Column[];
    hidden: readonly string[];
    onToggle: (id: string) => void;
}

/** Окно «Колонки» (шестерёнка): обязательные отмечены и недоступны, точка на кнопке — часть колонок скрыта. */
export function ColumnPicker({ columns, hidden, onToggle }: ColumnPickerProps): JSX.Element {
    const popover = usePopover();
    const menuId = useId();
    const hiddenCount = columns.filter((column) => !column.required && hidden.includes(column.id)).length;
    const label = hiddenCount > 0 ? `Настроить колонки (скрыто: ${hiddenCount})` : 'Настроить колонки';

    return (
        <div className={cn('dropdown me-columns', hiddenCount > 0 && 'me-columns--filtered')} ref={popover.rootRef}>
            <button
                ref={popover.buttonRef}
                type="button"
                className="btn btn-icon"
                title={label}
                aria-label={label}
                aria-haspopup="dialog"
                aria-expanded={popover.open}
                aria-controls={popover.open ? menuId : undefined}
                onClick={popover.toggle}
            >
                <i className="ti ti-settings" aria-hidden="true" />
            </button>
            {popover.open && (
                <fieldset id={menuId} className="dropdown-menu dropdown-menu-end show me-columns__menu">
                    <legend className="dropdown-header">Отображаемые колонки</legend>
                    {columns.map((column) => (
                        <label key={column.id} className="dropdown-item form-check">
                            <input
                                className="form-check-input"
                                type="checkbox"
                                checked={column.required || !hidden.includes(column.id)}
                                disabled={column.required}
                                onChange={() => onToggle(column.id)}
                            />
                            <span className="form-check-label">{column.label}</span>
                        </label>
                    ))}
                </fieldset>
            )}
        </div>
    );
}

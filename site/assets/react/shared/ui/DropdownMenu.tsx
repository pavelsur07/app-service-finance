import { Floating } from '@/react/shared/ui/Floating';
import { useId } from 'react';
import type { ReactNode } from 'react';

import { usePopover } from './usePopover';

export interface DropdownMenuProps {
    /** Содержимое кнопки. */
    label: ReactNode;
    buttonClassName: string;
    ariaLabel?: string;
    panelClassName?: string;
    disabled?: boolean;
    firstFocus?: readonly string[];
    /** Пункты: `.dropdown-item`; `close` закрывает меню. */
    children: (close: () => void) => ReactNode;
}

/**
 * Меню действий у правого края кнопки. Положение фиксированное от кнопки: меню строки таблицы
 * не обрезается `.table-responsive`, у нижнего края экрана открывается вверх, у сайдбара — вправо
 * от кнопки: сайдбар лежит выше меню и закрыл бы его.
 */
export function DropdownMenu({
    label,
    buttonClassName,
    ariaLabel,
    panelClassName,
    disabled,
    firstFocus,
    children,
}: DropdownMenuProps): JSX.Element {
    const popover = usePopover(firstFocus);
    const { open, rootRef, buttonRef } = popover;
    const menuId = useId();
    return (
        <div className="dropdown" ref={rootRef}>
            <button
                ref={buttonRef}
                type="button"
                className={buttonClassName}
                disabled={disabled}
                aria-haspopup={panelClassName ? 'dialog' : 'menu'}
                aria-expanded={open}
                aria-controls={open ? menuId : undefined}
                aria-label={ariaLabel}
                onClick={popover.toggle}
            >
                {label}
            </button>
            {open && (
                <Floating anchor={popover.buttonRef} close={popover.close} alignEnd>
                    <div
                        id={menuId}
                        className={`dropdown-menu dropdown-menu-end show ${panelClassName ?? ''}`}
                        role={panelClassName ? 'dialog' : 'menu'}
                        aria-label={ariaLabel}
                    >
                        {children(popover.close)}
                    </div>
                </Floating>
            )}
        </div>
    );
}

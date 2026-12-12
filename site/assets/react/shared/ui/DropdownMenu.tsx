import { useLayoutEffect, useEffect, useId, useState } from 'react';
import type { CSSProperties, ReactNode } from 'react';
import { usePopover } from './usePopover';

export interface DropdownMenuProps {
    /** Содержимое кнопки. */
    label: ReactNode;
    buttonClassName: string;
    ariaLabel?: string;
    /** Пункты: `.dropdown-item`; `close` закрывает меню. */
    children: (close: () => void) => ReactNode;
}

const GAP = 4;
const MARGIN = 8;

/**
 * Меню действий у правого края кнопки. Положение фиксированное от кнопки: меню строки таблицы
 * не обрезается `.table-responsive`, у нижнего края экрана открывается вверх. Прокрутка закрывает.
 */
export function DropdownMenu({ label, buttonClassName, ariaLabel, children }: DropdownMenuProps): JSX.Element {
    const popover = usePopover();
    const { open, rootRef, buttonRef } = popover;
    const menuId = useId();
    const [style, setStyle] = useState<CSSProperties>({ visibility: 'hidden' });

    useLayoutEffect(() => {
        const button = buttonRef.current;
        const menu = rootRef.current?.querySelector<HTMLElement>('.dropdown-menu');
        if (!open || button === null || menu === null || menu === undefined) {
            setStyle({ visibility: 'hidden' });

            return;
        }
        const rect = button.getBoundingClientRect();
        const below = window.innerHeight - rect.bottom - GAP - MARGIN >= menu.offsetHeight;
        setStyle({
            position: 'fixed',
            right: Math.max(MARGIN, window.innerWidth - rect.right),
            left: 'auto',
            margin: 0,
            ...(below ? { top: rect.bottom + GAP } : { bottom: window.innerHeight - rect.top + GAP }),
        });
    }, [open, buttonRef, rootRef]);

    useEffect(() => {
        if (!open) {
            return undefined;
        }
        const hide = (event: Event): void => {
            if (!(event.target instanceof Node && rootRef.current?.contains(event.target))) {
                popover.close();
            }
        };
        window.addEventListener('scroll', hide, true);
        window.addEventListener('resize', hide);

        return () => {
            window.removeEventListener('scroll', hide, true);
            window.removeEventListener('resize', hide);
        };
    }, [open, rootRef, popover]);

    return (
        <div className="dropdown" ref={rootRef} onKeyDown={popover.onKeyDown}>
            <button
                ref={buttonRef}
                type="button"
                className={buttonClassName}
                aria-haspopup="menu"
                aria-expanded={open}
                aria-controls={open ? menuId : undefined}
                aria-label={ariaLabel}
                onClick={popover.toggle}
            >
                {label}
            </button>
            {open && (
                <div id={menuId} className="dropdown-menu dropdown-menu-end show" role="menu" style={style}>
                    {children(popover.close)}
                </div>
            )}
        </div>
    );
}

import { useId, useLayoutEffect, useState } from 'react';
import type { CSSProperties, ReactNode } from 'react';
import { MARGIN, menuLeft } from './menuLeft';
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

const GAP = 4;

/**
 * Меню действий у правого края кнопки. Положение фиксированное от кнопки: меню строки таблицы
 * не обрезается `.table-responsive`, у нижнего края экрана открывается вверх, у сайдбара — вправо
 * от кнопки: сайдбар лежит выше меню и закрыл бы его.
 */
export function DropdownMenu({ label, buttonClassName, ariaLabel, panelClassName, disabled, firstFocus, children }: DropdownMenuProps): JSX.Element {
    const popover = usePopover(firstFocus);
    const { open, rootRef, buttonRef } = popover;
    const menuId = useId();
    // Положение считается до отрисовки (layout effect): меню не мелькает на старом месте.
    const [style, setStyle] = useState<CSSProperties>({});

    useLayoutEffect(() => {
        const button = buttonRef.current;
        const menu = rootRef.current?.querySelector<HTMLElement>('.dropdown-menu');
        if (!open || button === null || menu === null || menu === undefined) {
            return undefined;
        }
        const place = (): void => {
            const rect = button.getBoundingClientRect();
            const area = {
                left: Math.max(0, button.closest('.page-wrapper')?.getBoundingClientRect().left ?? 0),
                right: Math.min(document.documentElement.clientWidth, document.body.clientWidth),
            };
            const space = window.innerHeight - rect.bottom - GAP - MARGIN;
            const above = rect.top - GAP - MARGIN;
            const below = space >= menu.offsetHeight || space >= above;
            setStyle({
                position: 'fixed',
                left: menuLeft({ anchor: rect, width: menu.offsetWidth, area }),
                maxWidth: area.right - area.left - 2 * MARGIN,
                maxHeight: Math.max(0, below ? space : above),
                overflowY: 'auto',
                right: 'auto',
                margin: 0,
                ...(below ? { top: rect.bottom + GAP } : { bottom: window.innerHeight - rect.top + GAP }),
            });
        };
        place();
        // Прокрутка (в том числе инерционная, пришедшая после клика) и смена размера — меню едет за кнопкой.
        window.addEventListener('scroll', place, { capture: true, passive: true });
        window.addEventListener('resize', place);

        return () => {
            window.removeEventListener('scroll', place, { capture: true });
            window.removeEventListener('resize', place);
        };
    }, [open, buttonRef, rootRef]);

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
                <div id={menuId} className={`dropdown-menu dropdown-menu-end show ${panelClassName ?? ''}`} role={panelClassName ? 'dialog' : 'menu'} aria-label={ariaLabel} style={style}>
                    {children(popover.close)}
                </div>
            )}
        </div>
    );
}

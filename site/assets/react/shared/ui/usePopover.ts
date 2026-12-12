import { useCallback, useEffect, useRef, useState } from 'react';
import type { KeyboardEvent, RefObject } from 'react';

const ITEM = '.dropdown-item:not(:disabled):not(.disabled)';
const FIRST_FOCUS = 'input:not([type="hidden"]), [aria-current="true"], .dropdown-item:not(:disabled)';

export interface Popover {
    open: boolean;
    toggle: () => void;
    /** Закрыть и вернуть фокус на кнопку. */
    close: () => void;
    rootRef: RefObject<HTMLDivElement>;
    buttonRef: RefObject<HTMLButtonElement>;
    onKeyDown: (event: KeyboardEvent<HTMLElement>) => void;
}

/**
 * Окно под кнопкой на состоянии React (не Bootstrap JS): клик мимо и Esc закрывают,
 * при открытии фокус — на поле, выбранный или первый пункт; стрелки ходят по пунктам.
 */
export function usePopover(): Popover {
    const [open, setOpen] = useState(false);
    const rootRef = useRef<HTMLDivElement>(null);
    const buttonRef = useRef<HTMLButtonElement>(null);

    useEffect(() => {
        if (!open) {
            return undefined;
        }
        const onPointer = (event: PointerEvent): void => {
            if (rootRef.current !== null && !rootRef.current.contains(event.target as Node)) {
                setOpen(false);
            }
        };
        document.addEventListener('pointerdown', onPointer);
        rootRef.current?.querySelector<HTMLElement>(`.dropdown-menu ${FIRST_FOCUS}`)?.focus();

        return () => document.removeEventListener('pointerdown', onPointer);
    }, [open]);

    const close = useCallback((): void => {
        setOpen(false);
        buttonRef.current?.focus({ preventScroll: true });
    }, []);

    const onKeyDown = (event: KeyboardEvent<HTMLElement>): void => {
        if (!open) {
            return;
        }
        if (event.key === 'Escape') {
            event.preventDefault();
            close();

            return;
        }
        if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') {
            return;
        }
        const items = [...(rootRef.current?.querySelectorAll<HTMLElement>(ITEM) ?? [])].filter((item) => !item.hidden);
        if (items.length === 0) {
            return;
        }
        event.preventDefault();
        const index = items.indexOf(document.activeElement as HTMLElement);
        const next = event.key === 'ArrowDown' ? (index + 1) % items.length : (index <= 0 ? items.length : index) - 1;
        items[next]?.focus();
    };

    return { open, toggle: () => setOpen((v) => !v), close, rootRef, buttonRef, onKeyDown };
}

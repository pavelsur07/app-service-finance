import { useCallback, useEffect, useRef, useState } from 'react';
import type { RefObject } from 'react';
import { useMenuKeys } from './useMenuKeys';

const ITEM = '.dropdown-item:not(:disabled):not(.disabled)';
/** Куда ставить фокус при открытии — по приоритету: поле, выбранный пункт, первый пункт. */
const FIRST_FOCUS = ['input:not([type="hidden"])', '[aria-current="true"]', '.dropdown-item:not(:disabled)'];

export interface Popover {
    open: boolean;
    toggle: () => void;
    /** Закрыть и вернуть фокус на кнопку. */
    close: () => void;
    rootRef: RefObject<HTMLDivElement>;
    buttonRef: RefObject<HTMLButtonElement>;
}

/**
 * Окно под кнопкой на состоянии React (не Bootstrap JS): клик мимо и Esc закрывают,
 * при открытии фокус — на поле, выбранный или первый пункт; стрелки ходят по пунктам.
 */
export function usePopover(firstFocus: readonly string[] = FIRST_FOCUS): Popover {
    const [open, setOpen] = useState(false);
    const rootRef = useRef<HTMLDivElement>(null);
    const buttonRef = useRef<HTMLButtonElement>(null);

    const menuRef = useRef<HTMLElement | null>(null);
    useEffect(() => {
        if (!open) {
            return undefined;
        }
        const onPointer = (event: PointerEvent): void => {
            if (rootRef.current !== null && !rootRef.current.contains(event.target as Node) && !menuRef.current?.contains(event.target as Node)) {
                setOpen(false);
            }
        };
        document.addEventListener('pointerdown', onPointer);
        // Без прокрутки: меню строки ставится fixed в том же кадре, фокус не должен двигать таблицу.
        const menu = document.getElementById(buttonRef.current?.getAttribute('aria-controls') ?? '') ?? rootRef.current?.querySelector<HTMLElement>('.dropdown-menu');
        menuRef.current = menu ?? rootRef.current;
        const target = firstFocus.map((selector) => menu?.querySelector<HTMLElement>(selector)).find((el) => el !== null && el !== undefined);
        target?.focus({ preventScroll: true });

        return () => document.removeEventListener('pointerdown', onPointer);
    }, [open, firstFocus]);

    const close = useCallback((): void => {
        setOpen(false);
        buttonRef.current?.focus({ preventScroll: true });
    }, []);

    const onKey = useCallback((event: KeyboardEvent): void => {
        if (event.key === 'Escape') {
            event.preventDefault();
            close();

            return;
        }
        if (event.target instanceof HTMLInputElement && ['date', 'month'].includes(event.target.type)) {
            return;
        }
        const items = [...(menuRef.current?.querySelectorAll<HTMLElement>(ITEM) ?? [])].filter((item) => !item.hidden);
        if (items.length === 0) {
            return;
        }
        event.preventDefault();
        const index = items.indexOf(document.activeElement as HTMLElement);
        const next = event.key === 'ArrowDown' ? (index + 1) % items.length : (index <= 0 ? items.length : index) - 1;
        items[next]?.focus();
    }, [close]);
    useMenuKeys(open, rootRef, onKey, menuRef);

    return { open, toggle: () => setOpen((v) => !v), close, rootRef, buttonRef };
}

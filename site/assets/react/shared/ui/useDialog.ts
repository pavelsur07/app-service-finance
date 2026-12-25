import { useEffect, useRef } from 'react';
import type { RefObject } from 'react';

const FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

/**
 * Поведение модального окна: страница не прокручивается, Esc закрывает, Tab не уходит
 * из окна, после закрытия фокус возвращается туда, где был.
 */
export function useDialog(onClose: () => void): RefObject<HTMLDivElement> {
    const ref = useRef<HTMLDivElement>(null);
    const onCloseRef = useRef(onClose);
    onCloseRef.current = onClose;

    useEffect(() => {
        const returnTo = document.activeElement instanceof HTMLElement ? document.activeElement : null;
        const overflow = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
        const dialog = ref.current;
        (dialog?.querySelector<HTMLElement>('[data-autofocus]') ?? dialog)?.focus();

        const onKeyDown = (event: KeyboardEvent): void => {
            if (event.key === 'Escape') {
                // Сначала закрывается открытый в окне список (usePopover), а не форма с введённым.
                if (dialog?.querySelector('.dropdown-menu.show')) {
                    return;
                }
                event.preventDefault();
                onCloseRef.current();

                return;
            }
            if (event.key !== 'Tab' || dialog === null) {
                return;
            }
            const focusable = [...dialog.querySelectorAll<HTMLElement>(FOCUSABLE)];
            const first = focusable[0];
            const last = focusable[focusable.length - 1];
            if (first === undefined || last === undefined) {
                event.preventDefault();

                return;
            }
            const inside = dialog.contains(document.activeElement) && document.activeElement !== dialog;
            if (event.shiftKey && (document.activeElement === first || !inside)) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && (document.activeElement === last || !inside)) {
                event.preventDefault();
                first.focus();
            }
        };
        document.addEventListener('keydown', onKeyDown, true);

        return () => {
            document.removeEventListener('keydown', onKeyDown, true);
            document.body.style.overflow = overflow;
            returnTo?.focus({ preventScroll: true });
        };
    }, []);

    return ref;
}

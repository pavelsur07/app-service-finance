import { useEffect } from 'react';
import type { RefObject } from 'react';

const KEYS = ['Escape', 'ArrowDown', 'ArrowUp'];

/**
 * Esc и стрелки в открытом меню острова. Bootstrap (Tabler) ловит эти клавиши на любом
 * `.dropdown-menu` слушателем document в фазе захвата — раньше React — и падает, не найдя
 * кнопки `data-bs-toggle`. Поэтому слушаем window в фазе захвата и дальше событие не пускаем.
 */
export function useMenuKeys(open: boolean, rootRef: RefObject<HTMLElement>, onKey: (event: KeyboardEvent) => void, portalRef?: RefObject<HTMLElement>): void {
    useEffect(() => {
        if (!open) {
            return undefined;
        }
        const listener = (event: KeyboardEvent): void => {
            if (!KEYS.includes(event.key) || (!rootRef.current?.contains(event.target as Node) && !portalRef?.current?.contains(event.target as Node))) {
                return;
            }
            // Поле-combobox (дерево статей) само ведёт курсор стрелками; Bootstrap стрелки из полей
            // ввода не трогает — отдаём их полю. Esc по-прежнему закрывает окно.
            if (event.key !== 'Escape' && event.target instanceof HTMLInputElement && event.target.getAttribute('role') === 'combobox') {
                return;
            }
            event.stopPropagation();
            onKey(event);
        };
        window.addEventListener('keydown', listener, true);

        return () => window.removeEventListener('keydown', listener, true);
    }, [open, rootRef, onKey, portalRef]);
}

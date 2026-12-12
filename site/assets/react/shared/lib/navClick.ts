import type { MouseEvent } from 'react';

/**
 * Обработчик ссылки острова: обычный клик меняет состояние без перезагрузки, а клик с
 * Ctrl/Cmd/Shift или колёсиком открывает адрес ссылки как обычно.
 */
export function navClick(onNavigate: () => void): (event: MouseEvent<HTMLAnchorElement>) => void {
    return (event) => {
        if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return;
        }
        event.preventDefault();
        onNavigate();
    };
}

import { useRef } from 'react';
import { columnWidth } from './preferences';

interface Props {
    label: string;
}

/** Ширина задаётся всему отчёту, включая остальные валюты. */
export function ColumnResize({ label }: Props): JSX.Element {
    const start = useRef(0);
    const resize = (button: HTMLButtonElement, width: number | null): void => {
        const viewport = button.closest<HTMLElement>('[data-report-scroll]');
        if (!viewport) return;
        viewport.style.setProperty('--report-column', width === null ? '' : columnWidth(width, viewport.clientWidth) + 'px');
    };

    return (
        <button type="button" className="report-resize d-print-none"
            aria-label={'Изменить ширину столбца «' + label + '»'}
            title="Потяните край или используйте стрелки. Двойной щелчок — вернуть ширину"
            onPointerDown={event => {
                if (event.button !== 0) return;
                const button = event.currentTarget;
                start.current = (button.parentElement?.offsetWidth ?? 0) - event.clientX;
                button.setPointerCapture(event.pointerId);
            }}
            onPointerMove={event => {
                if (event.currentTarget.hasPointerCapture(event.pointerId)) {
                    resize(event.currentTarget, start.current + event.clientX);
                }
            }}
            onDoubleClick={event => resize(event.currentTarget, null)}
            onKeyDown={event => {
                const button = event.currentTarget;
                if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
                    event.preventDefault();
                    resize(button, (button.parentElement?.offsetWidth ?? 0) + (event.key === 'ArrowLeft' ? -16 : 16));
                }
                if (event.key === 'Enter' || event.key === ' ') resize(button, null);
            }}
        />
    );
}

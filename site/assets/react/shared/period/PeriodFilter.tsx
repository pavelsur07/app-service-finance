import { useCallback, useEffect, useId, useMemo, useRef, useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import { useMenuKeys } from '@/react/shared/ui/useMenuKeys';
import { buildPeriodPresets, formatDateRu } from './periodPresets';

export interface PeriodFilterProps {
    from: string;
    to: string;
    onChange: (from: string, to: string) => void;
    /**
     * Период необязателен (список операций): границу можно не задавать, без периода кнопка —
     * «Выбрать период», в окне есть «Сбросить». Без `onReset` обе даты обязательны.
     */
    onReset?: () => void;
    /**
     * Своя раскладка: пресеты и кнопка диапазона в разных рядах строки фильтров.
     * По умолчанию они идут подряд.
     */
    layout?: (presets: ReactNode, range: ReactNode) => ReactNode;
}

/**
 * Период по DS, как фильтр «Операции ДДС» (`modules/cash/features/transactions-list/FilterBar.tsx`):
 * сегменты пресетов + кнопка с диапазоном, окно «Дата с / Дата по» → «Применить».
 * Одно место ввода дат: пресет подсвечен, когда диапазон совпал с ним, иначе подсвечена
 * кнопка диапазона. Окно — под состоянием React (не Bootstrap JS): Esc и клик мимо закрывают.
 */
export function PeriodFilter({ from, to, onChange, onReset, layout }: PeriodFilterProps): JSX.Element {
    const presets = useMemo(() => buildPeriodPresets(), []);
    const activePreset = presets.find((p) => p.from === from && p.to === to) ?? null;

    const [open, setOpen] = useState(false);
    const [draftFrom, setDraftFrom] = useState(from);
    const [draftTo, setDraftTo] = useState(to);
    const rootRef = useRef<HTMLDivElement>(null);
    const buttonRef = useRef<HTMLButtonElement>(null);
    const firstInputRef = useRef<HTMLInputElement>(null);
    const popId = useId();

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
        firstInputRef.current?.focus();

        return () => document.removeEventListener('pointerdown', onPointer);
    }, [open]);

    const toggle = (): void => {
        if (!open) {
            setDraftFrom(from);
            setDraftTo(to);
        }
        setOpen(!open);
    };

    const close = useCallback((): void => {
        setOpen(false);
        buttonRef.current?.focus({ preventScroll: true });
    }, []);

    const onKey = useCallback((event: KeyboardEvent): void => {
        if (event.key === 'Escape') {
            event.preventDefault();
            close();
        }
    }, [close]);
    useMenuKeys(open, rootRef, onKey);

    const optional = onReset !== undefined;
    const invalid = optional
        ? (draftFrom === '' && draftTo === '') || (draftFrom !== '' && draftTo !== '' && draftFrom > draftTo)
        : draftFrom === '' || draftTo === '' || draftFrom > draftTo;

    const apply = (event: FormEvent<HTMLFormElement>): void => {
        event.preventDefault();
        if (invalid) {
            return;
        }
        onChange(draftFrom, draftTo);
        close();
    };

    const empty = from === '' && to === '';
    const rangeLabel = optional && empty ? 'Выбрать период' : `${formatDateRu(from) || '…'} — ${formatDateRu(to) || '…'}`;

    const presetButtons = (
        <div className="vf-seg" role="group" aria-label="Период">
            {presets.map((preset) => {
                const isActive = preset === activePreset;

                return (
                    <button
                        key={preset.label}
                        type="button"
                        className={isActive ? 'active' : undefined}
                        aria-pressed={isActive}
                        title={`${formatDateRu(preset.from)} — ${formatDateRu(preset.to)}`}
                        onClick={() => onChange(preset.from, preset.to)}
                    >
                        {preset.label}
                    </button>
                );
            })}
        </div>
    );
    const rangeButton = (
        <div className="dropdown" ref={rootRef}>
            <button
                ref={buttonRef}
                type="button"
                className={`btn vf-ops-range${activePreset === null && !empty ? ' active' : ''}`}
                aria-haspopup="dialog"
                aria-expanded={open}
                aria-controls={open ? popId : undefined}
                aria-label={optional && empty ? rangeLabel : `Выбрать период: ${rangeLabel}`}
                onClick={toggle}
            >
                <i className="ti ti-calendar" aria-hidden="true" />
                {rangeLabel}
            </button>
            {open && (
                <div
                    id={popId}
                    className="dropdown-menu show vf-ops-pop vf-period-pop"
                    role="dialog"
                    aria-label="Выбрать период"
                >
                    <form onSubmit={apply} noValidate>
                        <div className="vf-ops-pop__body vf-ops-pop__pair">
                            <div>
                                <label className="form-label" htmlFor={`${popId}-from`}>Дата с</label>
                                <input
                                    ref={firstInputRef}
                                    type="date"
                                    id={`${popId}-from`}
                                    className="form-control"
                                    value={draftFrom}
                                    max={draftTo || undefined}
                                    onChange={(e) => setDraftFrom(e.target.value)}
                                />
                            </div>
                            <div>
                                <label className="form-label" htmlFor={`${popId}-to`}>Дата по</label>
                                <input
                                    type="date"
                                    id={`${popId}-to`}
                                    className="form-control"
                                    value={draftTo}
                                    min={draftFrom || undefined}
                                    onChange={(e) => setDraftTo(e.target.value)}
                                />
                            </div>
                        </div>
                        <div className="vf-ops-pop__footer">
                            {optional && !empty && (
                                <button
                                    type="button"
                                    className="btn btn-link"
                                    onClick={() => {
                                        onReset();
                                        close();
                                    }}
                                >
                                    Сбросить
                                </button>
                            )}
                            <button type="submit" className="btn btn-primary btn-sm" disabled={invalid}>
                                Применить
                            </button>
                        </div>
                    </form>
                </div>
            )}
        </div>
    );

    return layout ? <>{layout(presetButtons, rangeButton)}</> : <>{presetButtons}{rangeButton}</>;
}

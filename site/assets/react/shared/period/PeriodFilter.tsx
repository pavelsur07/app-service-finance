import { useId, useState } from 'react';
import { DropdownMenu } from '@/react/shared/ui/DropdownMenu';
import { buildMonthPresets, buildPeriodPresets, formatDateRu, resolvePeriodDraft, changeMonthDraft } from './periodPresets';
import type { PeriodMode, PeriodPreset } from './periodPresets';

export interface PeriodFilterProps {
    from: string;
    to: string;
    onChange: (from: string, to: string) => void;
    /** Разрешает пустой период и одну открытую границу. */
    onReset?: () => void;
    resetLabel?: string;
    /** Кнопка-пилюля в ряду фильтров: «Период», с выбором — «Период: этот месяц». */
    pillLabel?: string;
    maxDays?: number;
    monthLimits?: { min: string; max: string };
    mode?: PeriodMode;
    /** Серверные пресеты для отчётов со своей семантикой периода. */
    presets?: readonly PeriodPreset[];
    onPreset?: (preset: PeriodPreset) => void;
    disabled?: boolean;
    /** API допускает только готовые диапазоны. */
    presetsOnly?: boolean;
}

const PERIOD_FOCUS = ['.dropdown-item[aria-current="true"]', '.dropdown-item', 'input'];

/** Единая кнопка периода по образцу «Операций ДДС». */
export function PeriodFilter(props: PeriodFilterProps): JSX.Element {
    const { from, to, onChange, onReset, resetLabel = 'За всё время', mode = 'date', onPreset, disabled, pillLabel } = props;
    const presets = props.presets ?? (mode === 'date' ? buildPeriodPresets() : buildMonthPresets(new Date(), mode === 'month-range'));
    const active = presets.find((p) => p.from === from && p.to === to);
    const empty = !from && !to;
    const range = from === to ? formatDateRu(from) : `${formatDateRu(from) || '…'} — ${formatDateRu(to) || '…'}`;
    const month = mode === 'month' && from ? new Intl.DateTimeFormat('ru-RU', { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(new Date(from)) : range;
    const label = empty ? (onReset ? resetLabel : 'Выбрать период') : active?.label ?? month;
    const pill = empty ? pillLabel : `${pillLabel}: ${active?.label.toLowerCase() ?? month}`;

    return (
        <DropdownMenu
            label={pillLabel === undefined
                ? <><i className="ti ti-calendar" aria-hidden="true" />{label}</>
                : <><span className="vf-ops-pill__label">{pill}</span><i className="ti ti-chevron-down" aria-hidden="true" /></>}
            buttonClassName={`${pillLabel === undefined ? 'btn vf-ops-range' : 'vf-ops-pill'}${empty ? '' : ' active'}`}
            ariaLabel={`Выбрать период: ${label}`}
            panelClassName="vf-ops-pop vf-period-pop"
            firstFocus={PERIOD_FOCUS}
            disabled={disabled}
        >
            {(close) => (
                <>
                    <div className="vf-ops-pop__list">
                        {onReset && <button type="button" className="dropdown-item" aria-current={empty} onClick={() => { onReset(); close(); }}>{resetLabel}</button>}
                        {presets.map((preset) => (
                            <button key={preset.label} type="button" className="dropdown-item" aria-current={active === preset} onClick={() => {
                                if (onPreset) onPreset(preset);
                                else onChange(preset.from, preset.to);
                                close();
                            }}>
                                <span className="flex-grow-1">{preset.label}</span>
                                <span className="text-secondary small">{formatDateRu(preset.from)}{preset.from !== preset.to && ` — ${formatDateRu(preset.to)}`}</span>
                            </button>
                        ))}
                    </div>
                    {!props.presetsOnly && <PeriodDraft {...props} mode={mode} close={close} />}
                </>
            )}
        </DropdownMenu>
    );
}

function PeriodDraft({ from, to, mode, onChange, onReset, maxDays, monthLimits, close }: PeriodFilterProps & { mode: PeriodMode; close: () => void }): JSX.Element {
    const monthly = mode !== 'date';
    const [draft, setDraft] = useState({ from: monthly ? from.slice(0, 7) : from, to: monthly ? to.slice(0, 7) : to });
    const { from: draftFrom, to: draftTo } = draft;
    const change = (boundary: 'from' | 'to', value: string): void => {
        setDraft((current) => mode === 'month-range' ? changeMonthDraft(boundary, value, current) : { ...current, [boundary]: value });
    };
    const id = useId();
    const dates = resolvePeriodDraft(mode, draftFrom, draftTo, { optional: Boolean(onReset), original: { from, to }, maxDays, monthLimits });
    // Пустые поля — выбор ещё не начат: ошибкой их не помечаем, «Применить» недоступна.
    const invalid = !dates && (draftFrom !== '' || draftTo !== '');
    const single = mode === 'month';

    return (
        <form className="vf-ops-period-custom" onSubmit={(event) => {
            event.preventDefault();
            if (dates) {
                onChange(dates.from, dates.to);
                close();
            }
        }} noValidate>
            <div className={`vf-ops-pop__body${single ? '' : ' vf-ops-pop__pair'}`}>
                <div>
                    <label className="form-label" htmlFor={`${id}-from`}>{single ? 'Месяц' : monthly ? 'С месяца' : 'Дата с'}</label>
                    <input type={monthly ? 'month' : 'date'} id={`${id}-from`} className="form-control" aria-invalid={invalid} aria-describedby={invalid ? `${id}-error` : undefined} value={draftFrom} min={monthly ? monthLimits?.min : undefined} max={monthly ? monthLimits?.max : draftTo || undefined} onChange={(e) => change('from', e.target.value)} />
                </div>
                {!single && <div>
                    <label className="form-label" htmlFor={`${id}-to`}>{monthly ? 'По месяц' : 'Дата по'}</label>
                    <input type={monthly ? 'month' : 'date'} id={`${id}-to`} className="form-control" aria-invalid={invalid} aria-describedby={invalid ? `${id}-error` : undefined} value={draftTo} min={monthly ? monthLimits?.min : draftFrom || undefined} max={monthly ? monthLimits?.max : undefined} onChange={(e) => change('to', e.target.value)} />
                </div>}
            </div>
            {invalid && <div id={`${id}-error`} className="small text-danger px-3 pb-2">Проверьте границы периода.{maxDays && ` До ${maxDays} дней включительно.`}{monthLimits && ` Годы ${monthLimits.min.slice(0, 4)}–${monthLimits.max.slice(0, 4)}.`}</div>}
            <div className="vf-ops-pop__footer">
                <button type="submit" className="btn btn-primary btn-sm" disabled={!dates}>Применить</button>
            </div>
        </form>
    );
}

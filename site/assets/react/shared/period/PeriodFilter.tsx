import { useId, useState } from 'react';
import { DropdownMenu } from '@/react/shared/ui/DropdownMenu';
import { buildMonthPresets, buildPeriodPresets, formatDateRu, resolvePeriodDraft } from './periodPresets';
import type { PeriodMode, PeriodPreset } from './periodPresets';

export interface PeriodFilterProps {
    from: string;
    to: string;
    onChange: (from: string, to: string) => void;
    /** Разрешает пустой период и одну открытую границу. */
    onReset?: () => void;
    mode?: PeriodMode;
    /** Серверные пресеты для отчётов со своей семантикой периода. */
    presets?: readonly PeriodPreset[];
    onPreset?: (preset: PeriodPreset) => void;
    disabled?: boolean;
}

const PERIOD_FOCUS = ['.dropdown-item[aria-current="true"]', '.dropdown-item', 'input'];

/** Единая кнопка периода по образцу «Операций ДДС». */
export function PeriodFilter(props: PeriodFilterProps): JSX.Element {
    const { from, to, onChange, onReset, mode = 'date', onPreset, disabled } = props;
    const presets = props.presets ?? (mode === 'date' ? buildPeriodPresets() : buildMonthPresets(new Date(), mode === 'month-range'));
    const active = presets.find((p) => p.from === from && p.to === to);
    const empty = !from && !to;
    const range = from === to ? formatDateRu(from) : `${formatDateRu(from) || '…'} — ${formatDateRu(to) || '…'}`;
    const month = mode === 'month' && from ? new Intl.DateTimeFormat('ru-RU', { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(new Date(from)) : range;
    const label = empty ? (onReset ? 'За всё время' : 'Выбрать период') : active?.label ?? month;

    return (
        <DropdownMenu
            label={<><i className="ti ti-calendar" aria-hidden="true" />{label}</>}
            buttonClassName={`btn vf-ops-range${empty ? '' : ' active'}`}
            ariaLabel={`Выбрать период: ${label}`}
            panelClassName="vf-ops-pop vf-period-pop"
            firstFocus={PERIOD_FOCUS}
            disabled={disabled}
        >
            {(close) => (
                <>
                    <div className="vf-ops-pop__list">
                        {onReset && <button type="button" className="dropdown-item" aria-current={empty} onClick={() => { onReset(); close(); }}>За всё время</button>}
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
                    <PeriodDraft {...props} mode={mode} close={close} />
                </>
            )}
        </DropdownMenu>
    );
}

function PeriodDraft({ from, to, mode, onChange, onReset, close }: PeriodFilterProps & { mode: PeriodMode; close: () => void }): JSX.Element {
    const monthly = mode !== 'date';
    const [draftFrom, setDraftFrom] = useState(monthly ? from.slice(0, 7) : from);
    const [draftTo, setDraftTo] = useState(monthly ? to.slice(0, 7) : to);
    const id = useId();
    const dates = resolvePeriodDraft(mode, draftFrom, draftTo, Boolean(onReset));
    const single = mode === 'month';

    return (
        <form className="vf-ops-period-custom" onSubmit={(event) => {
            event.preventDefault();
            if (dates) {
                // Отчёт может быть открыт со старой ссылкой на часть месяца.
                onChange(mode === 'month-range' && draftFrom === from.slice(0, 7) ? from : dates.from,
                    mode === 'month-range' && draftTo === to.slice(0, 7) ? to : dates.to);
                close();
            }
        }} noValidate>
            <div className={`vf-ops-pop__body${single ? '' : ' vf-ops-pop__pair'}`}>
                <div>
                    <label className="form-label" htmlFor={`${id}-from`}>{single ? 'Месяц' : monthly ? 'С месяца' : 'Дата с'}</label>
                    <input type={monthly ? 'month' : 'date'} id={`${id}-from`} className="form-control" value={draftFrom} max={single ? undefined : draftTo || undefined} onChange={(e) => setDraftFrom(e.target.value)} />
                </div>
                {!single && <div>
                    <label className="form-label" htmlFor={`${id}-to`}>{monthly ? 'По месяц' : 'Дата по'}</label>
                    <input type={monthly ? 'month' : 'date'} id={`${id}-to`} className="form-control" value={draftTo} min={draftFrom || undefined} onChange={(e) => setDraftTo(e.target.value)} />
                </div>}
            </div>
            <div className="vf-ops-pop__footer">
                <button type="submit" className="btn btn-primary btn-sm" disabled={!dates}>Применить</button>
            </div>
        </form>
    );
}

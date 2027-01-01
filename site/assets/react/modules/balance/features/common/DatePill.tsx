import { FieldError } from '@/react/shared/ui/FieldError';
import { useId, useState } from 'react';
import type { FormEvent } from 'react';
import { FilterPill } from '@/react/shared/filters/FilterPill';
import { ListPicker } from '@/react/shared/filters/ListPicker';
import type { PickerItem } from '@/react/shared/filters/ListPicker';
import { formatDateRu } from '@/react/shared/period/periodPresets';
import { isDate } from './dates';

export interface DatePillProps {
    label: string;
    active: boolean;
    icon?: string;
    dialogLabel: string;
    options: readonly { label: string; date: string }[];
    selected: string;
    /** Пункт «без даты» первым в списке. */
    noneLabel?: string;
    /** Первая доступная дата. */
    min?: string;
    /** Последняя доступная дата. */
    max: string;
    /** Подсказка, когда введена дата вне границ. */
    maxHint: string;
    /** null — выбран пункт «без даты». */
    onPick: (date: string | null) => void;
}

/** Выбор одной даты: готовые варианты и своя дата. */
export function DatePill({ label, active, icon, dialogLabel, options, selected, noneLabel, min = '', max, maxHint, onPick }: DatePillProps): JSX.Element {
    // id — подпись: в январе, апреле, июле и октябре конец прошлого месяца и квартала — одна дата.
    const items = options.map(({ label: name, date }): PickerItem => ({ id: name, label: name, hint: formatDateRu(date), disabled: date > max || date < min }));

    return (
        <FilterPill label={label} active={active} icon={icon} dialogLabel={dialogLabel}>
            {(close) => (
                <>
                    <ListPicker items={items} selectedId={options.find(({ date }) => date === selected)?.label ?? selected} allLabel={noneLabel} onSelect={(item) => { close(); onPick(options.find((option) => option.label === item?.id)?.date ?? null); }} />
                    <OwnDate min={min} max={max} maxHint={maxHint} onApply={(date) => { close(); onPick(date); }} />
                </>
            )}
        </FilterPill>
    );
}

function OwnDate({ min, max, maxHint, onApply }: Pick<DatePillProps, 'max' | 'maxHint'> & { min: string; onApply: (date: string) => void }): JSX.Element {
    const id = useId();
    const [draft, setDraft] = useState('');
    const [error, setError] = useState<string | null>(null);
    const submit = (event: FormEvent<HTMLFormElement>): void => {
        event.preventDefault();
        if (!isDate(draft)) {
            setError('Укажите дату.');
        } else if (draft > max || draft < min) {
            setError(maxHint);
        } else {
            onApply(draft);
        }
    };

    return (
        <form className="vf-br-own" onSubmit={submit} noValidate>
            <label htmlFor={id}>Другая дата</label>
            <div className="vf-br-own__row">
                <input id={id} type="date" className="form-control" min={min || undefined} max={max} value={draft} aria-invalid={error !== null} aria-describedby={error === null ? undefined : `${id}-error`} onChange={(e) => { setDraft(e.target.value); setError(null); }} />
                <button type="submit" className="btn">Показать</button>
            </div>
            {error !== null && <FieldError id={`${id}-error`} role="alert">{error}</FieldError>}
        </form>
    );
}

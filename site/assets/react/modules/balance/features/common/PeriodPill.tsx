import { FieldError } from '@/react/shared/ui/FieldError';
import { useId, useState } from 'react';
import type { FormEvent } from 'react';
import { FilterPill } from '@/react/shared/filters/FilterPill';
import { ListPicker } from '@/react/shared/filters/ListPicker';
import { isDate } from './dates';
import type { Period } from './periods';
import { findPeriod, periodLabel, periods } from './periods';

export interface PeriodPillProps {
    period: Period;
    today: string;
    onPick: (period: Period) => void;
}

/** Выбор периода: готовые варианты и свои даты не позже сегодняшней. */
export function PeriodPill({ period, today, onPick }: PeriodPillProps): JSX.Element {
    const items = periods(today);

    return (
        <FilterPill label={periodLabel(period, today)} active dialogLabel="Период">
            {(close) => {
                const pick = ({ from, to }: Period): void => {
                    close();
                    onPick({ from, to });
                };

                return (
                    <>
                        <ListPicker
                            items={items.map(({ label }) => ({ id: label, label }))}
                            selectedId={findPeriod(period, today) ?? ''}
                            onSelect={(item) => {
                                const found = items.find(({ label }) => label === item?.id);
                                if (found) {
                                    pick(found);
                                }
                            }}
                        />
                        <OwnPeriod period={period} today={today} onApply={pick} />
                    </>
                );
            }}
        </FilterPill>
    );
}

/** Почему период нельзя применить; null — можно. */
export function periodError({ from, to }: Period, today: string): string | null {
    if (!isDate(from) || !isDate(to)) {
        return 'Укажите обе даты.';
    }

    return from > to ? 'Начало позже окончания.' : to > today ? 'Дата не позже сегодняшней.' : null;
}

function OwnPeriod({ period, today, onApply }: { period: Period; today: string; onApply: (period: Period) => void }): JSX.Element {
    const id = useId();
    const [draft, setDraft] = useState(period);
    const [error, setError] = useState<string | null>(null);
    const submit = (event: FormEvent<HTMLFormElement>): void => {
        event.preventDefault();
        const problem = periodError(draft, today);
        if (problem === null) {
            onApply(draft);
        } else {
            setError(problem);
        }
    };
    const field = (name: 'from' | 'to', label: string): JSX.Element => (
        <input
            type="date"
            className="form-control"
            aria-label={label}
            max={today}
            value={draft[name]}
            aria-invalid={error !== null}
            aria-describedby={error === null ? undefined : `${id}-error`}
            onChange={(e) => { setDraft({ ...draft, [name]: e.target.value }); setError(null); }}
        />
    );

    return (
        <form className="vf-br-own vf-mv-own" onSubmit={submit} noValidate aria-labelledby={`${id}-title`}>
            <span id={`${id}-title`} className="vf-mv-own__title">Свои даты</span>
            <div className="vf-br-own__row">{field('from', 'С даты')}{field('to', 'По дату')}</div>
            {error !== null && <FieldError id={`${id}-error`} className="mt-0" role="alert">{error}</FieldError>}
            <button type="submit" className="btn">Применить</button>
        </form>
    );
}

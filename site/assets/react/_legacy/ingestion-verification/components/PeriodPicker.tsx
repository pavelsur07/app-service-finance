import { PeriodFilter } from '@/react/shared/period/PeriodFilter';
import type { DateRangePeriod, MonthPeriod, MonthRangePeriod } from '../types';
import { monthInputValue, monthRangeEndValue, monthRangeStartValue, parseMonthInput } from '../utils/date';
import { resolvePeriodDraft } from '@/react/shared/period/periodPresets';

type PeriodPickerProps =
    | { mode: 'month'; value: MonthPeriod; onChange: (value: MonthPeriod) => void }
    | { mode: 'date-range'; value: DateRangePeriod; onChange: (value: DateRangePeriod) => void }
    | { mode: 'month-range'; value: MonthRangePeriod; onChange: (value: MonthRangePeriod) => void };

export default function PeriodPicker(props: PeriodPickerProps): JSX.Element {
    if (props.mode === 'date-range') {
        return <PeriodFilter {...props.value} onChange={(from, to) => props.onChange({ from, to })} />;
    }

    if (props.mode === 'month') {
        const month = monthInputValue(props.value);
        const dates = resolvePeriodDraft('month', month, '') ?? { from: '', to: '' };

        return <PeriodFilter {...dates} mode="month" onChange={(from) => props.onChange(parseMonthInput(from.slice(0, 7), props.value))} />;
    }

    const start = monthRangeStartValue(props.value);
    const end = monthRangeEndValue(props.value);
    const dates = resolvePeriodDraft('month-range', start, end) ?? { from: '', to: '' };

    return <PeriodFilter {...dates} mode="month-range" onChange={(from, to) => {
        const first = parseMonthInput(from.slice(0, 7), { year: props.value.yearFrom, month: props.value.monthFrom });
        const last = parseMonthInput(to.slice(0, 7), { year: props.value.yearTo, month: props.value.monthTo });
        props.onChange({ yearFrom: first.year, monthFrom: first.month, yearTo: last.year, monthTo: last.month });
    }} />;
}

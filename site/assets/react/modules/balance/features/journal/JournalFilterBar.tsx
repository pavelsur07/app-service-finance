import { ReferencePill } from '@/react/shared/reference-picker';
import { useMemo } from 'react';
import { FilterPill } from '@/react/shared/filters/FilterPill';
import { ListPicker } from '@/react/shared/filters/ListPicker';
import type { PickerSearch } from '@/react/shared/filters/ListPicker';
import { SearchBox } from '@/react/shared/filters/SearchBox';
import { clip } from '@/react/shared/format/clip';
import { PeriodFilter } from '@/react/shared/period/PeriodFilter';
import { buildPeriodPresets } from '@/react/shared/period/periodPresets';
import type { Choice, JournalFilters, JournalPageProps } from './journal.types';
import { hasFilters, KIND_CHOICES, SOURCES } from './journalUrl';

export interface JournalFilterBarProps extends Pick<JournalPageProps, 'today' | 'accounts' | 'authors'> {
    filters: JournalFilters;
    onChange: (next: Partial<JournalFilters>) => void;
    onReset: () => void;
}

/** Поиск и пилюли фильтров над списком документов. */
export function JournalFilterBar({ today, accounts, authors, filters, onChange, onReset }: JournalFilterBarProps): JSX.Element {
    const presets = useMemo(() => {
        const base = new Date(Number(today.slice(0, 4)), Number(today.slice(5, 7)) - 1, Number(today.slice(8)));

        return [...buildPeriodPresets(base), { label: 'Этот год', from: `${today.slice(0, 4)}-01-01`, to: today }];
    }, [today]);

    return (
        <div className="vf-br-bar">
            <SearchBox key={filters.search} value={filters.search} placeholder="Номер или основание" ariaLabel="Найти документ" onSubmit={(search) => onChange({ search })} />
            <PeriodFilter pillLabel="Период" resetLabel="Весь период" presets={presets} from={filters.from} to={filters.to} onChange={(from, to) => onChange({ from, to })} onReset={() => onChange({ from: '', to: '' })} />
            <ChoicePill name="Вид" allLabel="Все виды" choices={KIND_CHOICES} value={filters.kind} onPick={(kind) => onChange({ kind })} />
            <ChoicePill dictionary="balanceAccounts" name="Счёт" allLabel="Все счета" choices={accounts} value={filters.account_id} onPick={(id) => onChange({ account_id: id })} search={{ placeholder: 'Найти счёт', ariaLabel: 'Найти счёт', emptyText: 'Счёт не найден. Проверьте название.' }} />
            <ChoicePill name="Источник" allLabel="Все" choices={SOURCES} value={filters.source} onPick={(source) => onChange({ source })} />
            <ChoicePill dictionary="authors" name="Автор" allLabel="Все авторы" choices={authors} value={filters.author_id} onPick={(id) => onChange({ author_id: id })} />
            {hasFilters(filters) && <button type="button" className="btn btn-link vf-dl-reset" onClick={onReset}>Сбросить</button>}
        </div>
    );
}

interface ChoicePillProps {
    dictionary?: string;
    name: string;
    allLabel: string;
    choices: readonly Choice[];
    value: string;
    onPick: (id: string) => void;
    search?: PickerSearch;
}

function ChoicePill({ dictionary, name, allLabel, choices, value, onPick, search }: ChoicePillProps): JSX.Element {
    // id из старой ссылки, которого нет в списке: фильтр действует, названия нет.
    const label = choices.find(({ id }) => id === value)?.label ?? 'не найден';

    if (dictionary) {
        return <ReferencePill
            label={value === '' ? name : `${name}: ${clip(label)}`} dialogLabel={`Фильтр: ${name.toLowerCase()}`}
            items={choices} value={value} dictionary={dictionary}
            allLabel={allLabel} onChange={onPick} search={search}
        />;
    }
    return (
        <FilterPill label={value === '' ? name : `${name}: ${clip(label)}`} active={value !== ''} dialogLabel={`Фильтр: ${name.toLowerCase()}`} popClassName="vf-ops-pop--sm">
            {(close) => <ListPicker items={choices} selectedId={value} allLabel={allLabel} search={search} onSelect={(item) => { close(); onPick(item?.id ?? ''); }} />}
        </FilterPill>
    );
}

import { treeItems } from '@/react/shared/reference-picker/sources';
import { ReferencePill } from '@/react/shared/reference-picker';
import { useMemo, useState } from 'react';
import { treeFromFlat } from '@/dds_tree_rows.js';
import { FilterPill } from '@/react/shared/filters/FilterPill';
import { ListPicker } from '@/react/shared/filters/ListPicker';
import type { PickerItem, PickerSearch } from '@/react/shared/filters/ListPicker';

import { SearchBox } from '@/react/shared/filters/SearchBox';
import { PeriodFilter } from '@/react/shared/period/PeriodFilter';
import { clip } from '@/react/shared/format/clip';
import { navClick } from '@/react/shared/lib/navClick';
import { Modal } from '@/react/shared/ui/Modal';
import { amountLabel, EMPTY_CHOICES, withFilter } from './filters';
import type { FilterKey, Filters, ListState } from './filters';
import type { Choice, Choices } from './documents.types';
import { counterpartySearch } from '@/react/shared/lib/searchCounterparties';

interface FilterBarProps {
    state: ListState;
    choices: Choices;
    onChange: (state: ListState) => void;
    hrefFor: (state: ListState) => string;
    onCounterpartyPicked: (item: PickerItem) => void;
}


type FilterChoice = Choice & Pick<PickerItem, 'level' | 'selectable'>;

interface ChoicePillProps {
    dictionary?: string;
    label: string;
    allLabel: string;
    selected: string;
    items: FilterChoice[];
    unresolved: boolean;
    onChange: (id: string) => void;
    search?: PickerSearch;
    onPicked?: (item: PickerItem) => void;
}

function ChoicePill({ dictionary, label, allLabel, selected, items, unresolved, onChange, search, onPicked }: ChoicePillProps): JSX.Element {
    const name = items.find((item) => item.id === selected)?.label;
    if (dictionary) return <ReferencePill
        dictionary={dictionary}
        label={selected ? `${label}: ${clip(name ?? (unresolved ? '…' : 'не найден'))}` : label}
        dialogLabel={`Фильтр: ${label}`}
        items={items}
        value={selected}
        allLabel={allLabel}
        search={search}
        onSelect={(item) => {
            if (item) onPicked?.(item);
            onChange(item?.id ?? '');
        }}
    />;

    return (
        <FilterPill label={selected ? `${label}: ${clip(name ?? (unresolved ? '…' : 'не найден'))}` : label} active={Boolean(selected)} dialogLabel={`Фильтр: ${label}`} popClassName={search ? undefined : 'vf-ops-pop--sm'}>
            {(close) => <ListPicker items={items.map((item) => ({ ...item, hint: item.hint ?? undefined }))} selectedId={selected} allLabel={allLabel} onSelect={(item) => { close(); if (item) onPicked?.(item); onChange(item?.id ?? ''); }} search={search} />}
        </FilterPill>
    );
}

interface AmountFormProps { from: string; to: string; onApply: (from: string, to: string) => void }
function AmountForm({ from, to, onApply }: AmountFormProps): JSX.Element {
    const [min, setMin] = useState(from);
    const [max, setMax] = useState(to);

    return (
        <form onSubmit={(event) => { event.preventDefault(); onApply(min, max); }}>
            <div className="vf-ops-pop__body vf-ops-pop__pair">
                <label className="form-label">Сумма от, ₽<input className="form-control" inputMode="decimal" name="amountFrom" value={min} onChange={(event) => setMin(event.target.value)} autoComplete="off" /></label>
                <label className="form-label">Сумма до, ₽<input className="form-control" inputMode="decimal" name="amountTo" value={max} onChange={(event) => setMax(event.target.value)} autoComplete="off" /></label>
            </div>
            <div className="vf-ops-pop__footer">
                {(from || to) && <button className="btn btn-link" type="button" onClick={() => onApply('', '')}>Сбросить</button>}
                <button className="btn btn-primary btn-sm" type="submit">Применить</button>
            </div>
        </form>
    );
}

interface MoreFiltersProps { filters: Filters; choices: Choices; onClose: () => void; onApply: (filters: Filters) => void }
function MoreFilters({ filters, choices, onClose, onApply }: MoreFiltersProps): JSX.Element {
    const [draft, setDraft] = useState<Filters>({ type: filters.type, status: filters.status, number: filters.number });
    const select = (name: FilterKey, label: string, items: Choice[]): JSX.Element => (
        <label className="form-label mb-3">{label}
            <select className="form-select" name={name} value={draft[name] ?? ''} onChange={(event) => setDraft({ ...draft, [name]: event.target.value })}>
                <option value="">Все</option>
                {items.map((item) => <option key={item.id} value={item.id}>{item.label}</option>)}
            </select>
        </label>
    );

    return (
        <Modal title="Ещё фильтры" onClose={onClose} footer={<>
            <button type="button" className="btn btn-link" onClick={() => onApply({ type: '', status: '', number: '' })}>Сбросить</button>
            <button type="submit" form="document-more-filters" className="btn btn-primary">Применить</button>
        </>}>
            <form id="document-more-filters" className="d-flex flex-column" onSubmit={(event) => { event.preventDefault(); onApply(draft); }}>
                {select('type', 'Тип', choices.types)}
                {select('status', 'Статус', choices.statuses)}
                <label className="form-label">Номер документа<input className="form-control" name="number" value={draft.number ?? ''} onChange={(event) => setDraft({ ...draft, number: event.target.value })} /></label>
            </form>
        </Modal>
    );
}

export function FilterBar({ state, choices, onChange, hrefFor, onCounterpartyPicked }: FilterBarProps): JSX.Element {
    const { filters } = state;
    const [moreOpen, setMoreOpen] = useState(false);
    const set = (patch: Filters): void => onChange(withFilter(state, patch));
    const categoryTree = useMemo(() => treeFromFlat(choices.categories), [choices.categories]);
    const unresolved = choices === EMPTY_CHOICES;
    const categoryName = choices.categories.find((category) => category.id === filters.category)?.name;
    const amount = amountLabel(filters.amountFrom, filters.amountTo);
    const moreCount = Number(Boolean(filters.status)) + Number(Boolean(filters.number));
    const choice = (key: FilterKey, label: string, allLabel: string, items: FilterChoice[], search?: PickerSearch): JSX.Element => (
        <ChoicePill
            dictionary={
                key === 'counterpartyId'
                    ? 'counterparties'
                    : key === 'projectDirection'
                      ? 'projects'
                      : key === 'responsibilityCenter'
                        ? 'centers'
                        : undefined
            }
            label={label}
            allLabel={allLabel}
            selected={filters[key] ?? ''}
            items={items}
            unresolved={unresolved}
            search={search}
            onPicked={key === 'counterpartyId' ? onCounterpartyPicked : undefined}
            onChange={(id) => set({ [key]: id })}
        />
    );

    return (
        <div className="vf-card-bar d-print-none">
            <div className="vf-card-bar__row">
                <SearchBox key={filters.q ?? ''} value={filters.q ?? ''} placeholder="Описание, статья, № документа" ariaLabel="Поиск по описанию, статье, номеру и контрагенту" onSubmit={(q) => set({ q })} />
                <PeriodFilter from={filters.dateFrom ?? ''} to={filters.dateTo ?? ''} onChange={(dateFrom, dateTo) => set({ dateFrom, dateTo })} onReset={() => set({ dateFrom: '', dateTo: '' })} />
            </div>
            <div className="vf-card-bar__row">
                <div className="vf-seg" role="group" aria-label="Направление">
                    {[{ value: '', label: 'Все' }, { value: 'income', label: 'Доходы' }, { value: 'expense', label: 'Расходы' }].map(({ value, label }) => {
                        const active = (filters.direction ?? '') === value;
                        const next = withFilter(state, { direction: value });

                        return <a key={value} href={hrefFor(next)} className={active ? 'active' : undefined} aria-current={active ? 'true' : undefined} onClick={navClick(() => onChange(next))}>{label}</a>;
                    })}
                </div>
                <span className="vf-caps-label vf-docs__pills-label">Фильтры</span>
                {choice('type', 'Тип', 'Все типы', choices.types)}
                {choice('projectDirection', 'Проект', 'Все проекты', choices.projects)}
                {choice('responsibilityCenter', 'ЦФО', 'Все ЦФО', choices.responsibilityCenters)}
                <ReferencePill
                    tree
                    dictionary="pl"
                    label={
                        filters.category
                            ? `Статья: ${clip(categoryName ?? (unresolved ? '…' : 'не найдена'))}`
                            : 'Статья ОПиУ'
                    }
                    dialogLabel="Фильтр по статье ОПиУ"
                    items={treeItems(categoryTree, true)}
                    value={filters.category ?? ''}
                    allLabel="Все статьи"
                    onChange={(id) =>
                        set({ category: id, includeChildren: choices.categories.some((c) => c.parentId === id) ? '1' : '' })
                    }
                />
                {choice('counterpartyId', 'Контрагент', 'Все контрагенты', choices.counterparties, counterpartySearch)}
                <FilterPill label={amount ? `Сумма: ${amount}` : 'Сумма'} active={Boolean(amount)} dialogLabel="Фильтр по сумме" popClassName="vf-ops-pop--sm">
                    {(close) => <AmountForm from={filters.amountFrom ?? ''} to={filters.amountTo ?? ''} onApply={(amountFrom, amountTo) => { close(); set({ amountFrom, amountTo }); }} />}
                </FilterPill>
                <button type="button" className={`vf-ops-pill${moreCount ? ' active' : ''}`} onClick={() => setMoreOpen(true)} aria-haspopup="dialog">
                    <i className="ti ti-adjustments-horizontal" aria-hidden="true" /> Ещё фильтры {moreCount > 0 && <span className="vf-ops-filterbar__count">{moreCount}<span className="visually-hidden"> применено</span></span>}
                </button>
            </div>
            {moreOpen && <MoreFilters filters={filters} choices={choices} onClose={() => setMoreOpen(false)} onApply={(patch) => { setMoreOpen(false); set(patch); }} />}
        </div>
    );
}

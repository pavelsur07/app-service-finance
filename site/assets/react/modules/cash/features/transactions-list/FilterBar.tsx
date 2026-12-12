import { useMemo, useState } from 'react';
import type { FormEvent } from 'react';
import { FilterPill } from '@/react/shared/filters/FilterPill';
import { CategoryTreePicker } from '@/react/shared/filters/CategoryTreePicker';
import { ListPicker } from '@/react/shared/filters/ListPicker';
import type { PickerItem } from '@/react/shared/filters/ListPicker';
import { navClick } from '@/react/shared/lib/navClick';
import { PeriodFilter } from '@/react/shared/period/PeriodFilter';
import { treeFromFlat } from '@/dds_tree_rows.js';
import { amountLabel, clip, moreCount, withFilter } from './filters';
import type { CategoryRef, Filters, NamedRef } from './filters';
import { searchCounterparties } from './transactions.api';

export interface FilterBarProps {
    filters: Filters;
    accounts: readonly NamedRef[];
    categories: readonly CategoryRef[];
    currencies: readonly string[];
    counterparties: readonly PickerItem[];
    counterpartyName: string | null;
    onChange: (filters: Filters) => void;
    /** Выбран контрагент из поиска — запомнить подпись. */
    onCounterpartyPicked: (item: PickerItem) => void;
    hrefFor: (filters: Filters) => string;
    onMoreFilters: () => void;
}

const DIRECTIONS = [
    { value: '', label: 'Все' },
    { value: 'INFLOW', label: 'Приток' },
    { value: 'OUTFLOW', label: 'Отток' },
] as const;

/** Строка фильтров по эталону Operations.dc.html, без перезагрузки страницы. */
export function FilterBar(props: FilterBarProps): JSX.Element {
    const { filters, onChange } = props;
    const set = (patch: Filters): void => onChange(withFilter(filters, patch));
    const account = props.accounts.find((a) => a.id === filters.accountId);
    const category = props.categories.find((c) => c.id === filters.categoryId);
    const amount = amountLabel(filters.amountMin, filters.amountMax);
    const more = moreCount(filters);
    const accountItems = useMemo(() => props.accounts.map((a) => ({ id: a.id, label: a.name })), [props.accounts]);
    const categoryTree = useMemo(() => treeFromFlat(props.categories), [props.categories]);
    const currencyItems = useMemo(() => props.currencies.map((c) => ({ id: c, label: c })), [props.currencies]);

    return (
        <div className="vf-ops-filterbar d-print-none">
            <div className="vf-ops-filterbar__row">
                <SearchBox key={filters.q ?? ''} value={filters.q ?? ''} onSubmit={(q) => set({ q })} />

                <PeriodFilter
                    from={filters.dateFrom ?? ''}
                    to={filters.dateTo ?? ''}
                    onChange={(dateFrom, dateTo) => set({ dateFrom, dateTo })}
                    onReset={() => set({ dateFrom: '', dateTo: '' })}
                />

                <div className="vf-ops-filterbar__spacer" />

                <div className="vf-ops-seg" role="group" aria-label="Направление">
                    {DIRECTIONS.map((d) => {
                        const active = (filters.direction ?? '') === d.value;
                        const next = withFilter(filters, { direction: d.value });

                        return (
                            <a
                                key={d.label}
                                href={props.hrefFor(next)}
                                className={active ? 'active' : undefined}
                                aria-current={active ? 'true' : undefined}
                                onClick={navClick(() => onChange(next))}
                            >
                                {d.label}
                            </a>
                        );
                    })}
                </div>
            </div>

            <div className="vf-ops-filterbar__row vf-ops-filterbar__row--pills">
                <span className="vf-ops-label">Фильтры</span>

                <FilterPill label={account ? `Счёт: ${clip(account.name)}` : 'Счёт'} active={account !== undefined} dialogLabel="Фильтр по счёту" popClassName="vf-ops-pop--sm">
                    {(close) => (
                        <ListPicker items={accountItems} selectedId={filters.accountId ?? ''} allLabel="Все счета" onSelect={(item) => { close(); set({ accountId: item?.id ?? '' }); }} />
                    )}
                </FilterPill>

                <FilterPill label={category ? `Статья: ${clip(category.name)}` : 'Статья ДДС'} active={category !== undefined} dialogLabel="Фильтр по статье ДДС">
                    {(close) => (
                        <CategoryTreePicker
                            tree={categoryTree}
                            selectedId={filters.categoryId ?? ''}
                            allLabel="Все статьи"
                            placeholder="Название статьи"
                            // Группа — со вложенными статьями (includeChildren), как в отчёте ДДС.
                            onSelect={(picked) => { close(); set({ categoryId: picked?.id ?? '', includeChildren: picked?.group ? '1' : '' }); }}
                        />
                    )}
                </FilterPill>

                <FilterPill
                    label={filters.counterpartyId ? `Контрагент: ${clip(props.counterpartyName ?? filters.counterpartyId)}` : 'Контрагент'}
                    active={Boolean(filters.counterpartyId)}
                    dialogLabel="Фильтр по контрагенту"
                >
                    {(close) => (
                        <ListPicker
                            items={props.counterparties}
                            selectedId={filters.counterpartyId ?? ''}
                            allLabel="Все контрагенты"
                            onSelect={(item) => {
                                close();
                                if (item !== null) {
                                    props.onCounterpartyPicked(item);
                                }
                                set({ counterpartyId: item?.id ?? '' });
                            }}
                            search={{
                                placeholder: 'Название или ИНН',
                                ariaLabel: 'Найти контрагента по названию или ИНН',
                                emptyText: 'Никого не нашли. Проверьте название или ИНН.',
                                hint: 'Начните вводить название или ИНН',
                                load: searchCounterparties,
                            }}
                        />
                    )}
                </FilterPill>

                <FilterPill label={filters.currency ? `Валюта: ${filters.currency}` : 'Валюта'} active={Boolean(filters.currency)} dialogLabel="Фильтр по валюте" popClassName="vf-ops-pop--sm">
                    {(close) => (
                        <ListPicker items={currencyItems} selectedId={filters.currency ?? ''} allLabel="Все валюты" onSelect={(item) => { close(); set({ currency: item?.id ?? '' }); }} />
                    )}
                </FilterPill>

                <FilterPill label={amount ? `Сумма: ${amount}` : 'Сумма'} active={amount !== ''} dialogLabel="Фильтр по сумме" popClassName="vf-ops-pop--sm">
                    {(close) => (
                        <AmountForm
                            min={filters.amountMin ?? ''}
                            max={filters.amountMax ?? ''}
                            onApply={(amountMin, amountMax) => { close(); set({ amountMin, amountMax }); }}
                        />
                    )}
                </FilterPill>

                <button type="button" className={more ? 'vf-ops-pill active' : 'vf-ops-pill'} onClick={props.onMoreFilters} aria-haspopup="dialog">
                    <i className="ti ti-adjustments-horizontal" aria-hidden="true" />
                    Ещё фильтры
                    {more > 0 && <span className="vf-ops-filterbar__count">{more}<span className="visually-hidden"> применено</span></span>}
                </button>
            </div>
        </div>
    );
}

interface SearchBoxProps {
    value: string;
    onSubmit: (q: string) => void;
}

/** Бэкенд ищет только по описанию (description LIKE). */
function SearchBox({ value, onSubmit }: SearchBoxProps): JSX.Element {
    const [draft, setDraft] = useState(value);
    const submit = (event: FormEvent<HTMLFormElement>): void => {
        event.preventDefault();
        onSubmit(draft.trim());
    };

    return (
        <form className="vf-ops-search" role="search" onSubmit={submit}>
            <button type="submit" className="vf-ops-search__submit" aria-label="Найти"><i className="ti ti-search" aria-hidden="true" /></button>
            <input type="search" name="q" value={draft} onChange={(e) => setDraft(e.target.value)} className="form-control" placeholder="Описание операции" aria-label="Поиск по описанию" />
        </form>
    );
}

export interface AmountFormProps {
    min: string;
    max: string;
    onApply: (min: string, max: string) => void;
}

/** Сумма «от — до»; суммы хранятся без знака, знак — направление. */
export function AmountForm({ min, max, onApply }: AmountFormProps): JSX.Element {
    const [from, setFrom] = useState(min);
    const [to, setTo] = useState(max);

    return (
        <form
            onSubmit={(event) => {
                event.preventDefault();
                onApply(from.trim(), to.trim());
            }}
        >
            <div className="vf-ops-pop__body">
                <AmountFields from={from} to={to} onFrom={setFrom} onTo={setTo} idPrefix="ops-amount" />
            </div>
            <div className="vf-ops-pop__footer">
                <button type="button" className="btn btn-link" onClick={() => onApply('', '')}>Сбросить</button>
                <button type="submit" className="btn btn-primary btn-sm">Применить</button>
            </div>
        </form>
    );
}

export interface AmountFieldsProps {
    from: string;
    to: string;
    onFrom: (v: string) => void;
    onTo: (v: string) => void;
    idPrefix: string;
}

export function AmountFields({ from, to, onFrom, onTo, idPrefix }: AmountFieldsProps): JSX.Element {
    return (
        <>
            <div className="vf-ops-pop__pair">
                <div>
                    <label className="form-label" htmlFor={`${idPrefix}-min`}>От</label>
                    <input type="number" step="0.01" min="0" inputMode="decimal" id={`${idPrefix}-min`} value={from} onChange={(e) => onFrom(e.target.value)} className="form-control vf-num" placeholder="0,00" />
                </div>
                <div>
                    <label className="form-label" htmlFor={`${idPrefix}-max`}>До</label>
                    <input type="number" step="0.01" min="0" inputMode="decimal" id={`${idPrefix}-max`} value={to} onChange={(e) => onTo(e.target.value)} className="form-control vf-num" placeholder="0,00" />
                </div>
            </div>
            <div className="vf-ops-filters__hint">Сумма по модулю: расходы ищутся без знака минус</div>
        </>
    );
}

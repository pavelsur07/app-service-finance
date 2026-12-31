import { cn } from '@/react/shared/lib/cn';
import { AppliedFilters } from '@/react/shared/filters/AppliedFilters';
import { SearchBox } from '@/react/shared/filters/SearchBox';
import { navClick } from '@/react/shared/lib/navClick';
import { TYPES } from './counterparties.types';
import { chipsFor, EMPTY, withFilter } from './listState';
import type { ListState } from './listState';

export interface ListFiltersProps {
    state: ListState;
    hrefFor: (state: ListState) => string;
    onChange: (state: ListState) => void;
}

const TABS = [{ value: '', short: 'Все' }, ...TYPES];

/** Поиск, архив, тип и строка «Применено». */
export function ListFilters({ state, hrefFor, onChange }: ListFiltersProps): JSX.Element {
    const reset = { ...EMPTY, limit: state.limit };

    return (
        <>
            <div className="vf-card-bar d-print-none">
                <div className="vf-card-bar__row">
                    <SearchBox key={state.q} value={state.q} placeholder="Название или ИНН" ariaLabel="Поиск по названию или ИНН" onSubmit={(q) => onChange(withFilter(state, { q: q.slice(0, 255) }))} />
                    <label className="form-check form-switch">
                        <input className="form-check-input" type="checkbox" role="switch" checked={state.archived} onChange={(e) => onChange(withFilter(state, { archived: e.target.checked }))} />
                        <span className="form-check-label">Показывать архив</span>
                    </label>
                    <div className="vf-card-bar__spacer" />
                    <div className="vf-seg" role="group" aria-label="Тип контрагента">
                        {TABS.map((tab) => {
                            const next = withFilter(state, { type: tab.value });
                            const active = state.type === tab.value;

                            return <a key={tab.value} href={hrefFor(next)} className={cn(active && 'active')} aria-current={active || undefined} onClick={navClick(() => onChange(next))}>{tab.short}</a>;
                        })}
                    </div>
                </div>
            </div>
            <AppliedFilters
                items={chipsFor(state).map(({ label, without }) => ({ label, href: hrefFor(without), onRemove: () => onChange(without) }))}
                resetHref={hrefFor(reset)}
                onResetAll={() => onChange(reset)}
            />
        </>
    );
}

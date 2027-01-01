import { useMemo, type Dispatch, type SetStateAction } from 'react';
import { filterGroups, freeLeafIds, groupState, isLocked, setSelected, type FillGroup } from './fill-logic';
import styles from './BudgetGrid.module.css';

interface ArticlesProps {
    groups: FillGroup[];
    lockedNames: string[];
    categoryIds: Set<string>;
    setCategoryIds: Dispatch<SetStateAction<Set<string>>>;
    query: string;
    setQuery: (query: string) => void;
}

export function BudgetFillArticles({ groups, lockedNames, categoryIds, setCategoryIds, query, setQuery }: ArticlesProps): JSX.Element {
    const visible = useMemo(() => filterGroups(groups, query), [groups, query]);
    const visibleIds = useMemo(() => freeLeafIds(visible), [visible]);
    const selectedCount = groups.reduce((sum, group) => sum + groupState(group, categoryIds).selected, 0);
    const selectableCount = freeLeafIds(groups).length;

    return (
        <section aria-labelledby="budget-fill-articles">
            <div className={styles.fillSectionHead}>
                <span id="budget-fill-articles" className="form-label mb-0">
                    Статьи <span className={styles.fillCount} data-budget-fill-count>· Выбрано {selectedCount} из {selectableCount}</span>
                </span>
                <span>
                    <button type="button" className="btn btn-link btn-sm p-0" onClick={() => setCategoryIds((ids) => setSelected(ids, visibleIds, true))}>все</button>
                    <button type="button" className="btn btn-link btn-sm p-0 ms-3" onClick={() => setCategoryIds((ids) => setSelected(ids, visibleIds, false))}>ни одной</button>
                </span>
            </div>
            <input
                type="search"
                className="form-control mb-2"
                placeholder="Найти статью"
                aria-label="Найти статью"
                value={query}
                onChange={(event) => setQuery(event.target.value)}
            />
            <div className={styles.fillList} role="group" aria-labelledby="budget-fill-articles" data-budget-fill-list>
                {visible.map((group) => {
                    const state = groupState(group, categoryIds);
                    const free = group.leaves.filter((row) => !isLocked(row)).map((row) => row.id);

                    return (
                        <div key={group.id} role="group" aria-label={group.name}>
                            <label className={`${styles.fillRow} ${styles.fillGroupRow}`}>
                                <input
                                    type="checkbox"
                                    className="form-check-input m-0"
                                    checked={state.state === 'on'}
                                    disabled={state.total === 0}
                                    aria-checked={state.state === 'mixed' ? 'mixed' : state.state === 'on'}
                                    ref={(element) => {
                                        if (element !== null) {
                                            element.indeterminate = state.state === 'mixed';
                                        }
                                    }}
                                    onChange={() => setCategoryIds((ids) => setSelected(ids, free, state.state !== 'on'))}
                                />
                                <span className={styles.fillRowName}>{group.name}</span>
                                <span className={styles.fillCount}>{state.selected} из {state.total}</span>
                            </label>
                            {group.leaves.map((row) => {
                                const locked = isLocked(row);

                                return (
                                    <label key={row.id} className={`${styles.fillRow} ${styles.fillLeafRow}${locked ? ` ${styles.fillLocked}` : ''}`}>
                                        <input
                                            type="checkbox"
                                            className="form-check-input m-0"
                                            checked={!locked && categoryIds.has(row.id)}
                                            disabled={locked}
                                            onChange={() => setCategoryIds((ids) => setSelected(ids, [row.id], !ids.has(row.id)))}
                                        />
                                        <span className={styles.fillRowName}>{row.name}</span>
                                        {locked && <span className={styles.fillBadge}>правило</span>}
                                    </label>
                                );
                            })}
                        </div>
                    );
                })}
                {visible.length === 0 && <div className={styles.fillEmpty}>Ничего не найдено</div>}
            </div>
            {lockedNames.length > 0 && (
                <div className={styles.fillHint}>Статьи с правилом «% от строки» ({lockedNames.join(', ')}) пересчитаются автоматически.</div>
            )}
        </section>
    );
}

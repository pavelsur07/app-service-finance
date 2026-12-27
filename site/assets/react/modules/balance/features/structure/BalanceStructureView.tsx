import { CategoryNameCell } from '@/react/shared/category-tree/CategoryNameCell';
import { CategoryTreeCard } from '@/react/shared/category-tree/CategoryTreeCard';
import type { CategoryTreeView } from '@/react/shared/category-tree/useCategoryTree';
import { cn } from '@/react/shared/lib/cn';
import { DropdownMenu } from '@/react/shared/ui/DropdownMenu';
import { Modal } from '@/react/shared/ui/Modal';
import type { Article } from './structure.types';

interface BalanceStructureViewProps {
    newUrl: string | null;
    moveUrl: string | null;
    total: number;
    tree: CategoryTreeView<Article>;
    selected: Article | null;
    onSelect: (item: Article | null) => void;
}

const archiveLabel = (item: Article): string => item.archived ? 'Вернуть из архива' : 'Архивировать';

export function BalanceStructureView({ newUrl, moveUrl, total, tree, selected, onSelect }: BalanceStructureViewProps): JSX.Element {
    return (
        <>
            <div className="vf-ops-head">
                <div className="vf-ops-head__title">
                    <h1>Статьи баланса</h1>
                    <p className="vf-ops-head__lead">В активе и пассиве можно создать до четырёх уровней статей. Счета находятся в конечных статьях.</p>
                </div>
                {newUrl && (
                    <div className="btn-list vf-cat-actions">
                        <a className="btn btn-primary" href={newUrl}><i className="ti ti-plus me-1" aria-hidden="true" />Создать статью</a>
                    </div>
                )}
            </div>
            {total === 0 ? (
                <div className="card vf-cat-empty">Структура ещё не создана.</div>
            ) : (
                <CategoryTreeCard
                    tree={{ ...tree, busy: false }}
                    label="Статьи баланса"
                    columns={['Статья', 'Сторона', 'Назначение', 'Код', 'Уровень']}
                    total={`Всего статей: ${total}`}
                    legend={
                        <>
                            <span><i className="ti ti-folder" aria-hidden="true" /><b>Группа</b> объединяет вложенные статьи</span>
                            <span><i className="ti ti-file-text" aria-hidden="true" /><b>Конечная статья</b> содержит счета</span>
                        </>
                    }
                    renderRow={(row, searching) => {
                        const { item } = row;
                        const { actions } = item;
                        const group = item.kind === 'group';
                        const side = item.type === 'asset' ? 'Актив' : 'Пассив';
                        const kind = group ? 'Группа' : 'Конечная статья';

                        return (
                            <tr key={item.id} data-category={item.id} className={cn('vf-cat-row', group && 'is-subtotal', item.archived && 'is-disabled', row.hit && 'is-hit')}>
                                <CategoryNameCell row={row} searching={searching} href={item.cardUrl} onToggle={() => tree.toggle(item.id)}>
                                    {item.archived && <span className="badge bg-secondary-lt ms-1">В архиве</span>}
                                    <div className="small text-secondary d-md-none">{[side, kind, item.code].filter(Boolean).join(' · ')}</div>
                                </CategoryNameCell>
                                <td>{side}<div className="small text-secondary vf-cat-compact-kind">{kind}</div></td>
                                <td><span className="vf-cat-type"><i className={group ? 'ti ti-folder' : 'ti ti-file-text'} aria-hidden="true" />{kind}</span></td>
                                <td><code className="vf-cat-code">{item.code ?? '—'}</code></td>
                                <td>{row.depth + 1}</td>
                                <td className="vf-cat-act">
                                    {actions && moveUrl && (
                                        <DropdownMenu label={<i className="ti ti-dots" aria-hidden="true" />} buttonClassName="btn vf-ops-icon vf-cat-more" ariaLabel={`Действия: ${item.name}`}>
                                            {(close) => (
                                                <>
                                                    <a className="dropdown-item" role="menuitem" href={actions.editUrl}><i className="ti ti-pencil me-2" aria-hidden="true" />Изменить</a>
                                                    <form method="post" action={moveUrl}>
                                                        <input type="hidden" name="_token" value={actions.moveToken} />
                                                        <input type="hidden" name="category_id" value={item.id} />
                                                        {!row.first && <button className="dropdown-item" role="menuitem" name="direction" value="up"><i className="ti ti-arrow-up me-2" aria-hidden="true" />Выше</button>}
                                                        {!row.last && <button className="dropdown-item" role="menuitem" name="direction" value="down"><i className="ti ti-arrow-down me-2" aria-hidden="true" />Ниже</button>}
                                                    </form>
                                                    <button type="button" className="dropdown-item" role="menuitem" onClick={() => { close(); onSelect(item); }}>
                                                        <i className="ti ti-archive me-2" aria-hidden="true" />{archiveLabel(item)}…
                                                    </button>
                                                </>
                                            )}
                                        </DropdownMenu>
                                    )}
                                </td>
                            </tr>
                        );
                    }}
                />
            )}
            {selected?.actions && (
                <Modal
                    title={`${archiveLabel(selected)} «${selected.name}»?`}
                    onClose={() => onSelect(null)}
                    footer={
                        <form method="post" action={selected.actions.archiveUrl} className="btn-list">
                            <input type="hidden" name="_token" value={selected.actions.archiveToken} />
                            <input type="hidden" name="archive" value={selected.archived ? '0' : '1'} />
                            <button type="button" className="btn" onClick={() => onSelect(null)}>Отмена</button>
                            <button type="submit" className="btn btn-primary">{archiveLabel(selected)}</button>
                        </form>
                    }
                >
                    История и остатки сохранятся.
                </Modal>
            )}
        </>
    );
}

import { DropdownMenu } from '@/react/shared/ui/DropdownMenu';
import type { MoveDirection } from './useCategoryTree';

export interface CategoryRowMenuProps {
    name: string;
    editHref: string;
    /** null — вложенную добавить нельзя. */
    newChildHref: string | null;
    canMoveUp: boolean;
    canMoveDown: boolean;
    onMove: (direction: MoveDirection) => void;
    /** null — пункта «Удалить…» нет. */
    onDelete: (() => void) | null;
    onExplain?: () => void;
}

/** Меню «⋯» строки дерева. */
export function CategoryRowMenu({ name, editHref, newChildHref, canMoveUp, canMoveDown, onMove, onDelete, onExplain }: CategoryRowMenuProps): JSX.Element {
    return (
        <DropdownMenu label={<i className="ti ti-dots" aria-hidden="true" />} buttonClassName="btn vf-ops-icon vf-cat-more" ariaLabel={`Действия: ${name}`}>
            {(close) => (
                <>
                    <a className="dropdown-item" role="menuitem" href={editHref}><i className="ti ti-pencil me-2" aria-hidden="true" />Изменить</a>
                    {onExplain && <button type="button" className="dropdown-item" role="menuitem" onClick={() => { close(); onExplain(); }}>Объяснить статью</button>}
                    {newChildHref !== null && (
                        <a className="dropdown-item" role="menuitem" href={newChildHref}><i className="ti ti-plus me-2" aria-hidden="true" />Добавить вложенную</a>
                    )}
                    {canMoveUp && (
                        <button type="button" className="dropdown-item" role="menuitem" onClick={() => { close(); onMove('up'); }}><i className="ti ti-arrow-up me-2" aria-hidden="true" />Выше</button>
                    )}
                    {canMoveDown && (
                        <button type="button" className="dropdown-item" role="menuitem" onClick={() => { close(); onMove('down'); }}><i className="ti ti-arrow-down me-2" aria-hidden="true" />Ниже</button>
                    )}
                    {onDelete !== null && (
                        <>
                            <div className="dropdown-divider" />
                            <button type="button" className="dropdown-item text-danger" role="menuitem" onClick={() => { close(); onDelete(); }}><i className="ti ti-trash me-2" aria-hidden="true" />Удалить…</button>
                        </>
                    )}
                </>
            )}
        </DropdownMenu>
    );
}

import { CategoryNameCell } from '@/react/shared/category-tree/CategoryNameCell';
import { CategoryRowMenu } from '@/react/shared/category-tree/CategoryRowMenu';
import type { TreeRow } from '@/react/shared/category-tree/tree';
import type { MoveDirection } from '@/react/shared/category-tree/useCategoryTree';
import { cn } from '@/react/shared/lib/cn';
import { ROUTES } from './cashflowCategories.api';
import type { Category } from './cashflowCategories.types';
import { usageText } from './labels';

export interface CategoryRowProps {
    row: TreeRow<Category>;
    searching: boolean;
    canWrite: boolean;
    onToggle: () => void;
    onMove: (direction: MoveDirection) => void;
    onDelete: () => void;
}

const FLOWS = { in: 'Поступление', out: 'Выплата', both: '—' } as const;
const FLOW_KINDS = { OPERATING: 'операционная', INVESTING: 'инвестиционная', FINANCING: 'финансовая', TECHNICAL: 'техническая' } as const;

/** Строка дерева: название с метками, направление, связь с ОПиУ, код, использование и меню действий. */
export function CategoryRow({ row, searching, canWrite, onToggle, onMove, onDelete }: CategoryRowProps): JSX.Element {
    const { item } = row;

    return (
        <tr data-category={item.id} className={cn('vf-cat-row', item.system && 'is-system', item.disabled && 'is-disabled', row.hit && 'is-hit')}>
            <CategoryNameCell row={row} searching={searching} href={ROUTES.edit(item.id)} onToggle={onToggle}>
                {item.system && <span className="vf-cat-tag" title="Создаётся автоматически: удалить и переместить нельзя">системная</span>}
                {item.disabled && <span className="vf-cat-tag" title="Статья отключена в карточке">отключена</span>}
                {item.parentId === null && !item.system && <span className="vf-cat-tag" title="Вид деятельности: его наследуют вложенные статьи">{FLOW_KINDS[item.flowKind]}</span>}
            </CategoryNameCell>
            <td><span className={`vf-cat-flow is-${item.flow}`}>{FLOWS[item.flow]}</span></td>
            <td>
                <span
                    className={cn('vf-cat-pl', !item.allowPlDocument && 'is-none')}
                    title={item.allowPlDocument ? 'Можно создавать документ ОПиУ' : 'Нельзя создавать документ ОПиУ'}
                >
                    {item.plCategoryName ?? (item.allowPlDocument ? 'статья не выбрана' : '—')}
                </span>
            </td>
            <td><code className={cn('vf-cat-code', item.code === null && 'is-none')}>{item.code ?? '—'}</code></td>
            <td><span className={cn('vf-cat-used', item.transactions + item.links === 0 && 'is-none')}>{usageText(item, row.childCount > 0)}</span></td>
            <td className="vf-cat-act">
                {canWrite && (
                    <CategoryRowMenu
                        name={item.name}
                        editHref={ROUTES.edit(item.id)}
                        newChildHref={item.canHaveChildren ? ROUTES.newChild(item.id) : null}
                        canMoveUp={item.canMoveUp}
                        canMoveDown={item.canMoveDown}
                        onMove={onMove}
                        onDelete={item.system ? null : onDelete}
                    />
                )}
            </td>
        </tr>
    );
}

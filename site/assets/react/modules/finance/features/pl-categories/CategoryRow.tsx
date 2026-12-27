import { CategoryNameCell } from '@/react/shared/category-tree/CategoryNameCell';
import { CategoryRowMenu } from '@/react/shared/category-tree/CategoryRowMenu';
import type { TreeRow } from '@/react/shared/category-tree/tree';
import type { MoveDirection } from '@/react/shared/category-tree/useCategoryTree';
import { cn } from '@/react/shared/lib/cn';
import { formulaText, usageText } from './labels';
import { ROUTES } from './plCategories.api';
import type { Category } from './plCategories.types';

export interface CategoryRowProps {
    row: TreeRow<Category>;
    searching: boolean;
    canWrite: boolean;
    onToggle: () => void;
    onExplain: () => void;
    onMove: (direction: MoveDirection) => void;
    onDelete: () => void;
}

const TYPES = {
    LEAF_INPUT: { label: 'Статья', icon: 'ti-file-text', hint: 'Сюда попадают суммы из документов ОПиУ' },
    SUBTOTAL: { label: 'Итог', icon: 'ti-sum', hint: 'Сумма вложенных статей' },
    KPI: { label: 'Показатель', icon: 'ti-math-function', hint: 'Считается по формуле из кодов статей' },
} as const;
const FLOWS = { INCOME: 'Доход', EXPENSE: 'Расход', NONE: '—' } as const;

/** Строка дерева: название с формулой, тип, движение, код, использование и меню действий. */
export function CategoryRow({ row, searching, canWrite, onExplain, onToggle, onMove, onDelete }: CategoryRowProps): JSX.Element {
    const { item } = row;
    const type = TYPES[item.type];
    const bad = item.unknownCodes.length > 0;

    return (
        <tr data-category={item.id} className={cn('vf-cat-row', `is-${item.type.toLowerCase()}`, row.hit && 'is-hit')}>
            <CategoryNameCell row={row} searching={searching} href={ROUTES.edit(item.id)} onToggle={onToggle}>
                {item.subtracted && <span className="vf-cat-tag" title="Сумма статьи вычитается из итога">вычитается</span>}
                {item.formula !== null && <div className={cn('vf-cat-formula', bad && 'is-bad')}>{formulaText(item.formula)}</div>}
                {bad && <div className="vf-cat-bad"><i className="ti ti-alert-triangle" aria-hidden="true" />Неизвестный код: {item.unknownCodes.join(', ')}</div>}
                {!canWrite && <button type="button" className="btn btn-link btn-sm" onClick={onExplain}>Объяснить статью</button>}
            </CategoryNameCell>
            <td><span className="vf-cat-type" title={type.hint}><i className={`ti ${type.icon}`} aria-hidden="true" />{type.label}</span></td>
            <td><span className={`vf-cat-flow is-${item.flow.toLowerCase()}`}>{FLOWS[item.flow]}</span></td>
            <td><code className={cn('vf-cat-code', item.code === null && 'is-none')}>{item.code ?? '—'}</code></td>
            <td><span className={cn('vf-cat-used', item.documentOperations + item.links === 0 && 'is-none')}>{usageText(item)}</span></td>
            <td className="vf-cat-act">
                {canWrite && (
                    <CategoryRowMenu
                        onExplain={onExplain}
                        name={item.name}
                        editHref={ROUTES.edit(item.id)}
                        newChildHref={item.canHaveChildren ? ROUTES.newChild(item.id) : null}
                        canMoveUp={!row.first}
                        canMoveDown={!row.last}
                        onMove={onMove}
                        onDelete={onDelete}
                    />
                )}
            </td>
        </tr>
    );
}

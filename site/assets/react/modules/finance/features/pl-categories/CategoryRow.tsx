import { cn } from '@/react/shared/lib/cn';
import { DropdownMenu } from '@/react/shared/ui/DropdownMenu';
import { ROUTES } from './plCategories.api';
import type { MoveDirection } from './plCategories.types';
import { formulaText, usageText } from './tree';
import type { TreeRow } from './tree';

export interface CategoryRowProps {
    row: TreeRow;
    /** При поиске ветки раскрыты до совпавших статей, сворачивать нечего. */
    searching: boolean;
    canWrite: boolean;
    onToggle: () => void;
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
export function CategoryRow({ row, searching, canWrite, onToggle, onMove, onDelete }: CategoryRowProps): JSX.Element {
    const { item } = row;
    const type = TYPES[item.type];
    const usage = usageText(item);
    const bad = item.unknownCodes.length > 0;

    return (
        <tr data-category={item.id} className={cn('vf-pl-row', `is-${item.type.toLowerCase()}`, row.hit && 'is-hit')}>
            <td>
                <div className="vf-pl-cell" style={{ paddingLeft: 12 + row.depth * 24 }}>
                    {row.childCount > 0 && !searching ? (
                        <button type="button" className="vf-pl-toggle" aria-expanded={row.open} aria-label={`${row.open ? 'Свернуть' : 'Развернуть'} ${item.name}`} onClick={onToggle}>
                            <i className={cn('ti ti-chevron-right vf-pl-chev', row.open && 'is-open')} aria-hidden="true" />
                        </button>
                    ) : <span className="vf-pl-toggle" aria-hidden="true" />}
                    <div className="vf-pl-main">
                        <a className="vf-pl-name" href={ROUTES.edit(item.id)}>{item.name}</a>
                        {row.childCount > 0 && <span className="vf-pl-count" title="Вложенных статей">{row.childCount}</span>}
                        {item.subtracted && <span className="vf-pl-minus" title="Сумма статьи вычитается из итога">вычитается</span>}
                        {item.formula !== null && <div className={cn('vf-pl-formula', bad && 'is-bad')}>{formulaText(item.formula)}</div>}
                        {bad && <div className="vf-pl-bad"><i className="ti ti-alert-triangle" aria-hidden="true" />Неизвестный код: {item.unknownCodes.join(', ')}</div>}
                    </div>
                </div>
            </td>
            <td><span className="vf-pl-type" title={type.hint}><i className={`ti ${type.icon}`} aria-hidden="true" />{type.label}</span></td>
            <td><span className={`vf-pl-flow is-${item.flow.toLowerCase()}`}>{FLOWS[item.flow]}</span></td>
            <td><code className={cn('vf-pl-code', item.code === null && 'is-none')}>{item.code ?? '—'}</code></td>
            <td><span className={cn('vf-pl-used', item.documentOperations + item.links === 0 && 'is-none')}>{usage}</span></td>
            <td className="vf-pl-act">
                {canWrite && (
                    <DropdownMenu label={<i className="ti ti-dots" aria-hidden="true" />} buttonClassName="btn vf-ops-icon vf-pl-more" ariaLabel={`Действия: ${item.name}`}>
                        {(close) => (
                            <>
                                <a className="dropdown-item" role="menuitem" href={ROUTES.edit(item.id)}><i className="ti ti-pencil me-2" aria-hidden="true" />Изменить</a>
                                {item.canHaveChildren && (
                                    <a className="dropdown-item" role="menuitem" href={ROUTES.newChild(item.id)}><i className="ti ti-plus me-2" aria-hidden="true" />Добавить вложенную</a>
                                )}
                                {!row.first && (
                                    <button type="button" className="dropdown-item" role="menuitem" onClick={() => { close(); onMove('up'); }}><i className="ti ti-arrow-up me-2" aria-hidden="true" />Выше</button>
                                )}
                                {!row.last && (
                                    <button type="button" className="dropdown-item" role="menuitem" onClick={() => { close(); onMove('down'); }}><i className="ti ti-arrow-down me-2" aria-hidden="true" />Ниже</button>
                                )}
                                <div className="dropdown-divider" />
                                <button type="button" className="dropdown-item text-danger" role="menuitem" onClick={() => { close(); onDelete(); }}><i className="ti ti-trash me-2" aria-hidden="true" />Удалить…</button>
                            </>
                        )}
                    </DropdownMenu>
                )}
            </td>
        </tr>
    );
}

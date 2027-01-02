import { treeItems } from '@/react/shared/reference-picker/sources';
import { ReferenceCell } from '@/react/shared/reference-picker';

import type { TreeNode } from '@/dds_tree_rows.js';
import { Modal } from '@/react/shared/ui/Modal';
import { eligible } from './assignment';
import type { Assignment, Target, TransactionRow, TransactionsPageProps, Value } from './transactions.types';
import { counterpartySearch } from '@/react/shared/lib/searchCounterparties';

interface CategoryButtonProps {
    row?: TransactionRow;
    tree: TreeNode[];
    busy: boolean;
    onChoose: (id: string) => void;
}

export function CategoryButton({ row, tree, busy, onChoose }: CategoryButtonProps): JSX.Element {
    const direction = row?.direction === 'INFLOW' ? 'in' : 'out';
    const label = row ? 'Не распределено' : 'Назначить статью';

    return (
        <ReferenceCell
            label={label}
            buttonProps={{ 'aria-label': row ? `Назначить статью: ${label}` : label }}
            disabled={busy}
            tree
            items={treeItems(tree, false, (leaf) => !row || leaf.flow === 'both' || leaf.flow === direction)}
            dictionary="dds"
            value={row?.category_id ?? ''}
            onChange={onChoose}
        />
    );
}

export interface SelectionProps extends Pick<TransactionsPageProps, 'counterparties' | 'projectPairs'> {
    tree: TreeNode[];
    targets: Target[];
    allFound: boolean;
    foundCount?: number;
    selectFound: () => void;
    busy: boolean;
    chooseCategory: (id: string, rows?: Target[]) => void;
    assign: (field: Assignment['field'], value: Value, label: string, rows: Target[]) => void;
}

export function AssignmentControls(props: SelectionProps): JSX.Element {
    const { targets, projectPairs, foundCount, busy } = props;
    const rows = eligible(targets, 'counterparty');
    const disabled = busy || rows.length === 0;
    const projects = projectPairs.map((pair) => ({ id: pair.project_id + '/' + pair.center_id, label: pair.label }));

    return (
        <>
            {!props.allFound && foundCount !== undefined && foundCount > targets.length && (foundCount > 500
                ? <span>Найдено {foundCount}. За раз — до 500, сузьте фильтр</span>
                : <button type="button" className="btn btn-link vf-ops-all" disabled={busy} onClick={props.selectFound}>Выбрать все найденные ({foundCount})</button>)}
            {targets.length > rows.length && <span>При назначении пропускаются разбитые операции ({targets.length - rows.length})</span>}
            <CategoryButton tree={props.tree} busy={busy || eligible(targets).length === 0} onChoose={(id) => props.chooseCategory(id)} />
            <ReferenceCell
                label="Контрагент"
                disabled={disabled}
                items={props.counterparties}
                dictionary="counterparties"
                search={counterpartySearch}
                onSelect={(item) => {
                    if (item) props.assign('counterparty', item.id, item.label, rows);
                }}
            />
            <ReferenceCell
                label="Проект"
                disabled={disabled}
                items={projects}
                onChange={(id) => {
                    const pair = projectPairs.find((p) => p.project_id + '/' + p.center_id === id);
                    if (pair)
                        props.assign(
                            'project',
                            { project_id: pair.project_id, center_id: pair.center_id },
                            pair.label,
                            rows,
                        );
                }}
            />
        </>
    );
}

interface ConfirmCategoryProps {
    label: string;
    rows: Target[];
    onAssign: (rows: Target[]) => void;
    onClose: () => void;
}

export function ConfirmCategory({ label, rows, onAssign, onClose }: ConfirmCategoryProps): JSX.Element {
    const selected = eligible(rows);

    return (
        <Modal title={`Назначить статью «${label}»?`} onClose={onClose} footer={<>
            <button type="button" className="btn" onClick={onClose}>Отмена</button>
            <button type="button" className="btn btn-primary" disabled={!selected.length} onClick={() => onAssign(selected)}>Назначить ({selected.length})</button>
        </>}>
            <p>Получат статью: {selected.length}</p>
            <p className="mb-0">Не изменятся: {rows.length - selected.length} (с назначенной статьёй или разбитые).</p>
        </Modal>
    );
}

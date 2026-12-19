import { useState } from 'react';
import { CategoryTreePicker } from '@/react/shared/filters/CategoryTreePicker';
import type { TreeNode } from '@/dds_tree_rows.js';
import { ListPicker } from '@/react/shared/filters/ListPicker';
import { DropdownMenu } from '@/react/shared/ui/DropdownMenu';
import { Modal } from '@/react/shared/ui/Modal';
import { eligible } from './assignment';
import type { Assignment, Target, TransactionRow, TransactionsPageProps, Value } from './transactions.types';
import { searchCounterparties } from './transactions.api';

interface CategoryButtonProps {
    row?: TransactionRow;
    tree: TreeNode[];
    busy: boolean;
    onChoose: (id: string) => void;
}

export function CategoryButton({ row, tree, busy, onChoose }: CategoryButtonProps): JSX.Element {
    const direction = row?.direction === 'INFLOW' ? 'in' : 'out';
    const label = row ? (row.unallocated ? 'Не распределено' : row.categories[0]) : 'Назначить статью';

    return (
        <DropdownMenu
            label={<>{label} <i className="ti ti-chevron-down" aria-hidden="true" /></>}
            buttonClassName={row ? (row.unallocated ? 'vf-ops-badge-warn vf-ops-assign' : 'vf-ops-cat') : 'btn btn-sm btn-primary'}
            ariaLabel={row ? `Назначить статью: ${label}` : label}
            panelClassName="vf-ops-pop"
            disabled={busy}
        >
            {(close) => <CategoryTreePicker
                tree={tree}
                selectedId={row?.category_id ?? ''}
                pickGroups={false}
                flowOk={(leaf) => !row || leaf.flow === 'both' || leaf.flow === direction}
                onSelect={(picked) => {
                    if (picked) {
                        close();
                        onChoose(picked.id);
                    }
                }}
            />}
        </DropdownMenu>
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
    const rows = eligible(targets, false);
    const disabled = busy || rows.length === 0;
    const projects = projectPairs.map((pair) => ({ id: pair.project_id + '/' + pair.center_id, label: pair.label }));

    return (
        <>
            {!props.allFound && foundCount !== undefined && foundCount > targets.length && (foundCount > 500
                ? <span>Найдено {foundCount}. За раз — до 500, сузьте фильтр</span>
                : <button type="button" className="btn btn-link vf-ops-all" disabled={busy} onClick={props.selectFound}>Выбрать все найденные ({foundCount})</button>)}
            {targets.length > rows.length && <span>При назначении пропускаются разбитые операции ({targets.length - rows.length})</span>}
            <CategoryButton tree={props.tree} busy={disabled} onChoose={(id) => props.chooseCategory(id)} />
            <DropdownMenu label="Контрагент" buttonClassName="btn btn-sm dropdown-toggle" disabled={disabled} panelClassName="vf-ops-pop" ariaLabel="Контрагент">
                {(close) => <ListPicker
                    items={props.counterparties}
                    selectedId=""
                    search={{ placeholder: 'Название или ИНН', ariaLabel: 'Найти контрагента', emptyText: 'Контрагент не найден', load: searchCounterparties }}
                    onSelect={(item) => {
                        close();
                        if (item) props.assign('counterparty', item.id, item.label, rows);
                    }}
                />}
            </DropdownMenu>
            <DropdownMenu label="Проект" buttonClassName="btn btn-sm dropdown-toggle" disabled={disabled} panelClassName="vf-ops-pop" ariaLabel="Проект">
                {(close) => <ListPicker
                    items={projects}
                    selectedId=""
                    search={{ placeholder: 'Проект или ЦФО', ariaLabel: 'Найти проект', emptyText: 'Проект не найден' }}
                    onSelect={(item) => {
                        const pair = projectPairs.find((p) => p.project_id + '/' + p.center_id === item?.id);
                        close();
                        if (pair) props.assign('project', { project_id: pair.project_id, center_id: pair.center_id }, pair.label, rows);
                    }}
                />}
            </DropdownMenu>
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
    const [queue, setQueue] = useState(true);
    const all = eligible(rows, false);
    const waiting = eligible(rows, true);
    const selected = queue ? waiting : all;

    return (
        <Modal title={`Назначить статью «${label}»?`} onClose={onClose} footer={<>
            <button type="button" className="btn" onClick={onClose}>Отмена</button>
            <button type="button" className="btn btn-primary" disabled={!selected.length} onClick={() => onAssign(selected)}>Назначить ({selected.length})</button>
        </>}>
            <label className="form-check"><input className="form-check-input" type="radio" name="scope" checked={queue} onChange={() => setQueue(true)} />Только нераспределённым: {waiting.length}</label>
            <label className="form-check"><input className="form-check-input" type="radio" name="scope" checked={!queue} onChange={() => setQueue(false)} />Всем выбранным: {all.length}, прежняя статья будет заменена</label>
            {rows.length > all.length && <p>Разбитые операции пропускаются: {rows.length - all.length}</p>}
        </Modal>
    );
}

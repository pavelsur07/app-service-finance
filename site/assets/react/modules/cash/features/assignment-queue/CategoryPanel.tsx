import { ReferencePanel } from '@/react/shared/reference-picker/ReferencePanel';
import { treeItems } from '@/react/shared/reference-picker/sources';
import { useCallback, useState } from 'react';

import type { TreeLeaf, TreeNode } from '@/dds_tree_rows.js';
import type { NamedRef } from '../transactions-list/filters';
import styles from './Assignment.module.css';

export interface CategoryPanelProps {
    tree: TreeNode[];
    suggested: NamedRef[];
    recent: NamedRef[];
    /** Направление выбранных операций; null — разные. */
    flow: 'in' | 'out' | null;
    disabled: boolean;
    onChoose: (categoryId: string) => void;
}

/** Выбор статьи: предложенные, недавние и дерево. На телефоне — содержимое окна. */
export function CategoryPanel({ tree, suggested, recent, flow, disabled, onChoose }: CategoryPanelProps): JSX.Element {
    const [allFlows, setAllFlows] = useState(false);
    const flowOk = useCallback((leaf: TreeLeaf): boolean => allFlows || flow === null || leaf.flow === 'both' || leaf.flow === flow, [allFlows, flow]);
    const quick = (title: string, items: NamedRef[]): JSX.Element | null => (items.length === 0 ? null : (
        <div className={styles.quick}>
            <span className="vf-ops-label">{title}</span>
            {items.map((item) => <button key={item.id} type="button" className="btn btn-sm" onClick={() => onChoose(item.id)}>{item.name}</button>)}
        </div>
    ));

    return (
        <fieldset disabled={disabled}>
            <legend className="visually-hidden">Статья для выбранных операций</legend>
            {quick('Подходящие', suggested)}
            {quick('Недавние', recent)}
            <ReferencePanel
                tree
                items={treeItems(tree, false, flowOk)}
                onSelect={(picked) => picked && onChoose(picked.id)}
            />
            {flow !== null && (
                <label className={`form-check ${styles.flow}`}>
                    <input type="checkbox" className="form-check-input" checked={allFlows} onChange={(event) => setAllFlows(event.target.checked)} />
                    <span className="form-check-label">Показать статьи другого направления — для возвратов</span>
                </label>
            )}
        </fieldset>
    );
}

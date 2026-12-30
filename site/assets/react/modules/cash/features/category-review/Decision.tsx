import { useState } from 'react';
import type { ReactNode } from 'react';
import type { TreeNode } from '@/dds_tree_rows.js';
import { CategoryTreePicker } from '@/react/shared/filters/CategoryTreePicker';
import { DropdownMenu } from '@/react/shared/ui/DropdownMenu';
import type { ReviewRow } from './review.api';

export interface DecisionProps {
    /** Текущая статья; null — без статьи. */
    category: string | null;
    /** Пометки рядом со статьёй. */
    notes?: ReactNode;
    /** Сколько операций решается сразу. */
    count: number;
    /** Мультиразбивку правят на её странице. */
    splitsHref?: string;
    suggestions: ReviewRow['suggestions'];
    tree: readonly TreeNode[];
    canWrite: boolean;
    error?: string;
    /** null — «Верно». */
    onDecide: (categoryId: string | null) => void;
}

/** Нерешённая строка или группа: статья, «Верно», другая статья, подсказки в один клик. */
export function Decision({ category, notes, count, splitsHref, suggestions, tree, canWrite, error, onDecide }: DecisionProps): JSX.Element {
    const [picked, setPicked] = useState<string | null>(null);
    const many = count > 1;
    const pickLabel = category === null ? 'Выбрать статью' : 'Другая статья';

    return (
        <div className="vf-review-decision">
            <div className="vf-review-decision__current">
                {category === null ? <span className="vf-ops-badge-warn">Без статьи</span> : <span className="vf-ops-strong vf-review-clip" title={category}>{category}</span>}
                {notes}
            </div>
            {canWrite ? (
                <>
                    <div className="vf-review-decision__actions">
                        {category !== null && (
                            <button type="button" className="btn btn-sm btn-outline-primary" onClick={() => onDecide(null)}>
                                <i className="ti ti-check me-1" aria-hidden="true" />{many ? `Верно для ${count}` : 'Верно'}
                            </button>
                        )}
                        {splitsHref !== undefined ? <a className="btn btn-sm" href={splitsHref}>Изменить разбивку</a> : (
                            <DropdownMenu label={picked === null ? pickLabel : nameOf(tree, picked)} buttonClassName="btn btn-sm dropdown-toggle vf-review-pick" panelClassName="vf-ops-pop">
                                {(close) => (
                                    <CategoryTreePicker
                                        tree={tree}
                                        selectedId={picked ?? ''}
                                        pickGroups={false}
                                        onSelect={(item) => {
                                            close();
                                            if (item !== null) {
                                                // Одна операция решается сразу, группа — кнопкой: операций много.
                                                if (many) {
                                                    setPicked(item.id);
                                                } else {
                                                    onDecide(item.id);
                                                }
                                            }
                                        }}
                                    />
                                )}
                            </DropdownMenu>
                        )}
                        {picked !== null && <button type="button" className="btn btn-sm btn-primary" onClick={() => onDecide(picked)}>Заменить у {count}</button>}
                    </div>
                    {suggestions.length > 0 && (
                        <div className="vf-review-suggest">
                            <span className="vf-ops-sub">{category === null ? 'Подходит' : 'Заменить'}{many && ` у ${count}`}:</span>
                            <div className="vf-review-suggest__list">
                                {suggestions.map((s) => (
                                    <button key={s.category_id} type="button" className="btn btn-sm vf-review-suggestion" title={s.name} onClick={() => onDecide(s.category_id)}>
                                        <span className="vf-review-clip">{s.name}</span><span className="vf-review-suggestion__source">{s.label}</span>
                                    </button>
                                ))}
                            </div>
                        </div>
                    )}
                </>
            ) : suggestions.map((s) => <div key={s.category_id} className="vf-ops-sub">{s.label}: {s.name}</div>)}
            {error !== undefined && <div className="vf-ops-sub text-danger" role="alert">{error}</div>}
        </div>
    );
}

function nameOf(nodes: readonly TreeNode[], id: string): string {
    for (const node of nodes) {
        const found = node.id === id ? node.name : 'children' in node && node.children !== undefined ? nameOf(node.children, id) : '';
        if (found !== '') {
            return found;
        }
    }

    return '';
}

export function Reasons({ reasons }: { reasons: ReviewRow['reasons'] }): JSX.Element {
    return <>{reasons.map((reason) => <span key={reason.code} className="badge bg-orange-lt vf-review-reason">{reason.label}</span>)}</>;
}

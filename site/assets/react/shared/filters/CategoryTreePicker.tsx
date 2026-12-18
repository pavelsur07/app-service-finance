import { useId, useMemo, useState } from 'react';
import type { CSSProperties, KeyboardEvent } from 'react';
import { treeRows } from '@/dds_tree_rows.js';
import type { TreeLeaf, TreeNode, TreeRow } from '@/dds_tree_rows.js';

export interface CategoryTreePickerProps {
    tree: readonly TreeNode[];
    selectedId: string;
    /** Строка «все» первой; без неё (поле формы) — только узлы дерева. */
    allLabel?: string;
    /** null — «все»; group — выбрана группа (фильтр «включая вложенные»). */
    onSelect: (picked: { id: string; group: boolean } | null) => void;
    placeholder?: string;
    /** false — группа только раскрывается (поле формы: статья без вложенных). */
    pickGroups?: boolean;
    /** Фильтр листьев (направление статьи); по умолчанию — все. */
    flowOk?: (leaf: TreeLeaf) => boolean;
}

const ALL_FLOWS = (): boolean => true;

/**
 * Дерево статей с поиском внутри окна пилюли — React-версия виджета `_dds_tree_picker`
 * (assets/dds_tree_picker.js, docs/design-system/components/dds-tree-picker): та же логика строк
 * (dds_tree_rows.js) и те же классы `.dds-tree__*`. Выбирается любой узел; шеврон группы
 * только раскрывает её.
 */
export function CategoryTreePicker({ tree, selectedId, allLabel, onSelect, placeholder = 'Найти статью', pickGroups = true, flowOk = ALL_FLOWS }: CategoryTreePickerProps): JSX.Element {
    const uid = useId();
    const [q, setQ] = useState('');
    const [collapsed, setCollapsed] = useState<ReadonlySet<string>>(() => new Set());
    const [cursor, setCursor] = useState(-1);
    const needle = q.trim();
    const rows = useMemo(() => treeRows(tree, { q: needle, collapsed, pickGroups, flowOk }), [tree, needle, collapsed, pickGroups, flowOk]);
    // «Все статьи» — первая строка без поиска, доступна стрелками, как в Twig-виджете.
    const allRow: TreeRow = { group: false, node: { id: '', name: allLabel ?? '', flow: 'both' }, depth: 0, count: 0, open: false, at: -1, pickable: true };
    const withAll = needle === '' && allLabel !== undefined;
    const pickable = withAll ? [allRow, ...rows.filter((r) => r.pickable)] : rows.filter((r) => r.pickable);
    // С поиском курсор сразу на первой найденной: Enter выбирает её.
    const active = cursor >= 0 ? Math.min(cursor, pickable.length - 1) : needle !== '' && pickable.length > 0 ? 0 : -1;
    const activeId = active >= 0 ? `${uid}-${pickable[active].node.id || 'all'}` : undefined;

    const toggle = (id: string): void => setCollapsed((prev) => {
        const next = new Set(prev);
        if (!next.delete(id)) next.add(id);

        return next;
    });
    const pick = (row: TreeRow): void => onSelect(row === allRow ? null : { id: row.node.id, group: 'children' in row.node });
    const onKey = (event: KeyboardEvent<HTMLInputElement>): void => {
        const n = pickable.length;
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            if (n > 0) setCursor(event.key === 'ArrowDown' ? (active + 1) % n : active <= 0 ? n - 1 : active - 1);
        } else if (event.key === 'Enter') {
            event.preventDefault();
            if (active >= 0) pick(pickable[active]);
        }
    };
    const name = (row: TreeRow): JSX.Element | string => {
        const text = row.node.name;
        if (needle === '' || row.at < 0) return text;

        return <>{text.slice(0, row.at)}<span className="dds-tree__hit">{text.slice(row.at, row.at + needle.length)}</span>{text.slice(row.at + needle.length)}</>;
    };

    return (
        <>
            <div className="vf-ops-pop__search">
                <i className="ti ti-search" aria-hidden="true" />
                <input
                    type="search"
                    className="form-control"
                    placeholder={placeholder}
                    aria-label="Найти статью по названию"
                    role="combobox"
                    aria-expanded="true"
                    aria-controls={`${uid}-tree`}
                    aria-activedescendant={activeId}
                    value={q}
                    onChange={(event) => { setQ(event.target.value); setCursor(-1); }}
                    onKeyDown={onKey}
                />
            </div>
            <div className="dds-tree" role="tree" id={`${uid}-tree`} aria-label="Статьи">
                {withAll && (
                    <button id={`${uid}-all`} type="button" role="treeitem" tabIndex={-1} className="dds-tree__row dds-tree__leaf dds-tree__all" aria-selected={selectedId === ''} data-cur={active === 0} onClick={() => onSelect(null)}>
                        <span className="dds-tree__name">{allLabel}</span>
                        <span className="dds-tree__check">{selectedId === '' ? '✓' : ''}</span>
                    </button>
                )}
                {rows.length === 0 && <div className="dds-pop__empty" role="status">Статья не найдена. Проверьте название.</div>}
                {rows.map((row) => {
                    const id = row.node.id;
                    const selected = id === selectedId;
                    const style = { '--d': row.depth } as CSSProperties;
                    const toggleBtn = row.group && (
                        <span
                            className="dds-tree__toggle"
                            role="button"
                            aria-label={row.open ? 'Свернуть' : 'Раскрыть'}
                            onClick={(event) => { event.stopPropagation(); toggle(id); }}
                        >
                            <i className="ti ti-chevron-right dds-tree__chev" aria-hidden="true" />
                        </span>
                    );

                    return row.pickable ? (
                        <button
                            key={id}
                            id={`${uid}-${id}`}
                            type="button"
                            role="treeitem"
                            tabIndex={-1}
                            className={`dds-tree__row ${row.group ? 'dds-tree__group' : 'dds-tree__leaf'}`}
                            data-d={row.depth}
                            style={style}
                            aria-level={row.depth + 1}
                            aria-expanded={row.group ? row.open : undefined}
                            aria-selected={selected}
                            data-cur={pickable[active]?.node.id === id}
                            onClick={() => pick(row)}
                        >
                            {toggleBtn}
                            <span className="dds-tree__name">{name(row)}</span>
                            {row.group && <span className="dds-tree__count">{row.count}</span>}
                            <span className="dds-tree__check">{selected ? '✓' : ''}</span>
                        </button>
                    ) : (
                        <button key={id} type="button" role="treeitem" tabIndex={-1} className="dds-tree__row dds-tree__group" data-d={row.depth} style={style} aria-level={row.depth + 1} aria-expanded={row.open} onClick={() => toggle(id)}>
                            <i className="ti ti-chevron-right dds-tree__chev" aria-hidden="true" />
                            <span className="dds-tree__name">{name(row)}</span>
                            <span className="dds-tree__count">{row.count}</span>
                        </button>
                    );
                })}
            </div>
        </>
    );
}

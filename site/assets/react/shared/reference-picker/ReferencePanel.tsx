import { useState, useEffect, useLayoutEffect, useMemo, useRef, useId } from 'react';
import type { CSSProperties, ReactNode, KeyboardEvent } from 'react';
import type { PickerItem, PickerSearch } from '../filters/ListPicker';
import { compactSelection, indexItems, leaves, recentIds, rowsFor, toggleSelection } from './model';
import type { ReferenceItem, Node } from './model';
import './reference.css';

export interface PanelProps {
    items: readonly ReferenceItem[];
    selectedId?: string;
    onSelect?: (item: PickerItem | null) => void;
    selectedIds?: readonly string[];
    onApply?: (ids: string[]) => void;
    search?: PickerSearch;
    allLabel?: string;
    dictionary?: string;
    tree?: boolean;
    selectAll?: boolean;
    includeDescendants?: boolean;
    requireSelection?: boolean;
    /** Для плоских фильтров после изменения отдаём только доступные id в порядке справочника. */
    inListOrder?: boolean;
    maxSelected?: number;
    status?: ReactNode;
    close?: () => void;
    children?: ReactNode;
    top?: ReactNode;
    recommended?: readonly string[];
    actions?: readonly { label: string; run: () => void }[];
    create?: (back: () => void, pick: (item: PickerItem) => void) => ReactNode;
}
export function ReferencePanel({
    items,
    selectedId,
    onSelect,
    selectedIds,
    onApply,
    search,
    allLabel,
    dictionary,
    tree,
    selectAll,
    includeDescendants,
    requireSelection,
    inListOrder,
    maxSelected,
    status,
    close,
    children,
    top,
    recommended,
    actions,
    create,
}: PanelProps): JSX.Element {
    const uid = useId();
    const [limit, setLimit] = useState(50);
    const [query, setQuery] = useState('');
    const [adding, setAdding] = useState(false);
    const [retry, setRetry] = useState(0);
    const [remote, setRemote] = useState<{ query: string; items: PickerItem[]; failed: boolean } | null>(null);
    const [initial] = useState(() => new Set(selectedIds));
    const [draft, setDraft] = useState(() => [...initial]);
    const [cursor, setCursor] = useState<number | null>(null);
    const root = useRef<HTMLDivElement>(null);
    const q = query.trim();
    const load = search?.load;
    const request = load && q.length >= 2 ? q : '';
    useEffect(() => {
        if (!load || !request) return;
        const controller = new AbortController();
        const signal = controller.signal;
        setRemote(null);
        const timer = window.setTimeout(() => {
            load(request, signal).then(
                (found) => {
                    if (!signal.aborted) setRemote({ query: request, items: found, failed: false });
                },
                () => {
                    if (!signal.aborted) setRemote({ query: request, items: [], failed: true });
                },
            );
        }, 250);
        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
    }, [request, load, retry]);
    const busy = !!request && remote?.query !== request;
    const data = useMemo(() => {
        const source = request ? (!busy && remote ? remote.items : []) : items;
        const index = indexItems(source);
        if (initial.size && !index.groups.size) index.all.sort((a, b) => Number(initial.has(b.id)) - Number(initial.has(a.id)));
        return index;
    }, [items, request, busy, remote, initial]);
    const [expanded, setExpanded] = useState(
        () =>
            new Set(
                data.all.length <= 15
                    ? data.groups
                    : data.all.filter((i) => i.id === selectedId || initial.has(i.id)).flatMap((i) => i.parents),
            ),
    );
    const [recent] = useState(() => (dictionary ? recentIds(dictionary) : []));
    const loadRecent = search?.loadRecent;
    const [resolved, setResolved] = useState<PickerItem[]>([]);
    useEffect(() => {
        if (!loadRecent || !recent.length || onApply) return;
        const controller = new AbortController();
        const { signal } = controller;
        loadRecent(recent, signal).then(
            (items) => {
                if (!signal.aborted) setResolved(items);
            },
            () => {
                // Недавние необязательны, обычный поиск остаётся доступен.
            },
        );
        return () => controller.abort();
    }, [loadRecent, recent, onApply]);
    const isTree = (tree || data.groups.size > 0) && !q;
    const searchable = !!search?.placeholder || !!load || tree || data.groups.size > 0 || items.length >= 8;
    const rows = useMemo(() => {
        const result = rowsFor(data, expanded, load ? '' : q);
        const recentItems = loadRecent ? indexItems(resolved) : data;
        const suggestions = recommended ?? ((loadRecent || items.length >= 8) ? recent : []);
        const prefix: typeof result = (!q && !onApply ? [...new Set(suggestions)] : []).flatMap((id) => {
            const item = recentItems.map.get(id);
            return item?.selectable
                ? [
                      {
                          item: { ...item, section: recommended ? 'Подходят по шаблону' : 'Недавние' },
                          depth: 0,
                          childCount: 0,
                          open: false,
                          hit: false,
                          first: false,
                          last: false,
                      },
                  ]
                : [];
        });
        if (!q && allLabel)
            prefix.unshift({
                item: indexItems([{ id: '', name: allLabel }]).all[0],
                depth: 0,
                childCount: 0,
                open: false,
                hit: false,
                first: false,
                last: false,
            });
        return [...prefix, ...result];
    }, [data, expanded, q, load, recommended, recent, loadRecent, resolved, items.length, allLabel, onApply]);
    const explicit = new Set(draft);
    const checked = includeDescendants
        ? new Set(data.all.filter(i => explicit.has(i.id) || i.parents.some(id => explicit.has(id))).map(i => i.id))
        : new Set(draft.flatMap((id) => leaves(data, id)));
    const unchanged = draft.length === initial.size && draft.every((id) => initial.has(id));
    const selection = inListOrder
        ? unchanged ? [...initial] : items.filter(({ id }) => explicit.has(id)).map(({ id }) => id)
        : draft;
    const count = inListOrder ? selection.length : checked.size;
    const pending = !!status && (draft.length > 0 || !initial.size);
    const exceeded = maxSelected !== undefined && draft.length > maxSelected;
    const empty = requireSelection && checked.size === 0;
    const selectEverything = (): void => {
        const ids = data.all.filter(i => i.selectable && (includeDescendants
            ? !i.parents.some(id => data.map.get(id)?.selectable)
            : !data.groups.has(i.id))).map(i => i.id);
        setDraft(includeDescendants ? ids : compactSelection(data, new Set(ids)));
    };
    const selected = rows.findIndex((r) => r.item.id === selectedId || initial.has(r.item.id));
    const firstHit = q ? rows.findIndex((row) => row.item.selectable) : selected;
    const active = Math.min(cursor ?? Math.max(0, firstHit), rows.length - 1);
    const rendered = Math.max(limit, active + 1);
    const toggle = (id: string): void =>
        setExpanded((prev) => {
            const next = new Set(prev);
            if (!next.delete(id)) next.add(id);
            return next;
        });
    const pick = (item: Node): void => {
        if (!item.selectable) {
            if (data.groups.has(item.id)) toggle(item.id);
            return;
        }
        if (onApply) {
            setDraft(toggleSelection(data, draft, item.id, includeDescendants));
            return;
        }
        if (dictionary && item.id && (load || items.length >= 8)) recentIds(dictionary, item.id);
        onSelect?.(item.id ? { id: item.id, label: item.label, hint: item.hint ?? undefined } : null);
    };
    const reset = (value: string): void => {
        setLimit(50);
        setQuery(value);
        setCursor(null);
    };
    useLayoutEffect(() => {
        if (!close || adding) return;
        root.current?.querySelector<HTMLElement>('[data-cursor]')?.focus({ preventScroll: true });
    }, [close, adding]);
    useLayoutEffect(() => {
        const row = root.current?.querySelector<HTMLElement>('[data-active=true]');
        const list = root.current?.querySelector<HTMLElement>('[data-reference-list]');
        if (!row || !list) return;
        const reveal = (): void => {
            const r = row.getBoundingClientRect(),
                l = list.getBoundingClientRect();
            list.scrollTop += Math.min(0, r.top - l.top) + Math.max(0, r.bottom - l.bottom);
        };
        reveal();
        const observer = new ResizeObserver(reveal);
        observer.observe(list);
        return () => observer.disconnect();
    }, [active, adding, rows]);
    useEffect(() => {
        if (!close) return;
        const key = (e: globalThis.KeyboardEvent): void => {
            if (!root.current || !(e.target instanceof Element) || e.target.closest('.vf-reference-panel') !== root.current) return;
            if (e.key === 'Escape') {
                e.preventDefault();
                e.stopPropagation();
                if (adding) setAdding(false);
                else if (query) reset('');
                else close();
            } else if (e.key === 'Tab') {
                e.stopPropagation();
                const buttons = [
                    ...root.current.querySelectorAll<HTMLElement>('a[href],input,select,button:not(:disabled),[data-cursor]'),
                ].filter((el) => el.tabIndex >= 0 && el.offsetWidth);
                if (document.activeElement === (e.shiftKey ? buttons[0] : buttons.at(-1))) close();
            }
        };
        window.addEventListener('keydown', key, true);
        return () => window.removeEventListener('keydown', key, true);
    }, [close, query, adding]);
    const keyDown = (e: KeyboardEvent): void => {
        const row = rows[active];
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            if (rows.length) setCursor((active + (e.key === 'ArrowDown' ? 1 : -1) + rows.length) % rows.length);
        } else if (e.key === 'Enter') {
            e.preventDefault();
            if (row) pick(row.item);
        } else if (!q && row?.childCount && ['ArrowRight', 'ArrowLeft'].includes(e.key)) {
            e.preventDefault();
            if (row.open !== (e.key === 'ArrowRight')) toggle(row.item.id);
        }
    };
    const control = {
        'aria-activedescendant': active >= 0 ? uid + '-' + active : undefined,
        'data-cursor': true,
        onKeyDown: keyDown,
    };
    if (adding && create)
        return (
            <div ref={root} className="vf-reference-panel">
                {create(
                    () => setAdding(false),
                    (item) => onSelect?.(item),
                )}
            </div>
        );
    return (
        <div ref={root} className="vf-reference-panel">
            {close && (
                <div className="vf-reference-bar vf-reference-mobile">
                    <button type="button" className="btn-close ms-auto" aria-label="Закрыть" onClick={close} />
                </div>
            )}
            {searchable && (
                <div className="vf-reference-bar">
                    <input
                        {...control}
                        role="combobox"
                        aria-controls={uid}
                        aria-expanded
                        aria-haspopup={isTree ? 'tree' : 'listbox'}
                        className="form-control"
                        placeholder={search?.placeholder ?? 'Найти'}
                        aria-label={search?.ariaLabel ?? 'Поиск'}
                        value={query}
                        onChange={(e) => reset(e.target.value)}
                    />
                </div>
            )}
            {top}
            <span className="visually-hidden" role="status">
                Найдено {rows.length}
            </span>
            <div
                id={uid}
                onScroll={(e) => {
                    const list = e.currentTarget;
                    if (rendered < rows.length && list.scrollTop + list.clientHeight >= list.scrollHeight - 120)
                        setLimit(rendered + 50);
                }}
                data-reference-list
                className="vf-reference-list"
                role={isTree ? 'tree' : 'listbox'}
                aria-multiselectable={!!onApply}
                aria-label="Значения"
                {...(!searchable ? { ...control, tabIndex: 0 } : {tabIndex: -1})}
            >
                {status ?? (busy ? (
                    <div role="status">Ищем…</div>
                ) : request && remote?.failed ? (
                    <div role="alert">
                        Не удалось загрузить.{' '}
                        <button type="button" onClick={() => setRetry(retry + 1)}>
                            Повторить
                        </button>
                    </div>
                ) : (
                    <>
                        {!rows.length && (!load || request) && <div className="p-3">{search?.emptyText ?? 'Ничего не найдено'}</div>}
                        {rows.slice(0, rendered).map(({ item, depth, childCount, open }, i) => {
                            const ids = onApply ? leaves(data, item.id) : [];
                            const implied = includeDescendants && checked.has(item.id) && !explicit.has(item.id);
                            const chosen = includeDescendants ? checked.has(item.id) : onApply
                                ? ids.length > 0 && ids.every((id) => checked.has(id))
                                : selectedId === item.id;
                            const mixed = !chosen && ids.some((id) => checked.has(id));
                            const section = item.section;
                            const path = q || section || !item.parentId ? item.path : '';
                            return (
                                <div key={item.id + '-' + i}>
                                    {section && section !== rows[i - 1]?.item.section && (
                                        <div className="dropdown-header">{section}</div>
                                    )}
                                    <div
                                        className="vf-reference-row"
                                        data-active={i === active}
                                        style={
                                            {
                                                '--indent': Math.min(3, depth) * 22 + Math.max(0, depth - 3) * 12 + 'px',
                                            } as CSSProperties
                                        }
                                        onMouseDown={(e) => e.preventDefault()}
                                    >
                                        {childCount > 0 && (
                                            <button
                                                type="button"
                                                tabIndex={-1}
                                                aria-label={open ? 'Свернуть' : 'Раскрыть'}
                                                onClick={() => toggle(item.id)}
                                            >
                                                {open ? '⌄' : '›'}
                                            </button>
                                        )}
                                        <button
                                            id={uid + '-' + i}
                                            value={item.id}
                                            data-selectable={item.selectable}
                                            type="button"
                                            tabIndex={-1}
                                            role={isTree ? 'treeitem' : 'option'}
                                            aria-level={isTree ? depth + 1 : undefined}
                                            aria-expanded={childCount ? open : undefined}
                                            aria-selected={chosen}
                                            aria-checked={onApply ? (mixed ? 'mixed' : chosen) : undefined}
                                            disabled={implied || (!item.selectable && !childCount)}
                                            onClick={() => {
                                                setCursor(i);
                                                pick(item);
                                            }}
                                        >
                                            {onApply && <b>{mixed ? '−' : chosen ? '☑' : '☐'}</b>}
                                            <span>
                                                {item.name}
                                                <small>
                                                    {[path, item.hint, item.disabledReason, item.archived ? 'В архиве' : '']
                                                        .filter(Boolean)
                                                        .join(' · ')}
                                                </small>
                                            </span>
                                            {item.aside && <strong className="vf-reference-aside">{item.aside}</strong>}
                                            {childCount > 0 && <small className="badge">{childCount}</small>}
                                            {chosen && !onApply && <b>✓</b>}
                                        </button>
                                    </div>
                                </div>
                            );
                        })}
                        {load && !request && <small>{search?.hint ?? 'Введите от двух символов'}</small>}
                        {rows.length > rendered && <small>Уточните запрос, показаны первые {rendered}</small>}
                        {request && rows.length === search?.limit && (
                            <small>Уточните запрос, показаны первые {rows.length}</small>
                        )}
                    </>
                ))}
            </div>
            {actions?.map(({label, run}) => (
                <button key={label} type="button" className="btn btn-link" onClick={() => {close?.(); run();}}>{label}</button>
            ))}
            {children}
            {create && (
                <button type="button" className="btn btn-link" onClick={() => setAdding(true)}>
                    + Добавить {dictionary === 'projects' ? 'проект' : 'контрагента'}
                </button>
            )}
            {onApply && (
                <div className="vf-reference-bar">
                    <small>{exceeded ? <span role="alert">Не больше {maxSelected}</span> : empty ? 'Выберите хотя бы одно значение.' : 'Выбрано ' + count}</small>
                    {selectAll && (
                        <button
                            type="button"
                            className="btn btn-link"
                            onClick={selectEverything}
                        >
                            Выбрать все
                        </button>
                    )}
                    <button type="button" className="btn btn-link ms-auto" onClick={() => setDraft([])}>
                        Сбросить
                    </button>
                    <button type="button" className="btn btn-primary" disabled={empty || exceeded || pending} onClick={() => onApply(selection)}>
                        Применить
                    </button>
                </div>
            )}
        </div>
    );
}

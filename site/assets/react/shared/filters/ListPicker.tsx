import { useEffect, useMemo, useState } from 'react';
import { cn } from '@/react/shared/lib/cn';

export interface PickerItem {
    id: string;
    label: string;
    hint?: string;
    /** Уровень дерева: 1 — корень, отступ `vf-ops-lvl-N` (до 5). */
    level?: number;
    /** Родительский узел проекта отображается заголовком без возможности выбора. */
    selectable?: boolean;
    /** Пункт виден, но сейчас недоступен. */
    disabled?: boolean;
}

export interface PickerSearch {
    placeholder: string;
    ariaLabel: string;
    emptyText: string;
    /** Поиск на сервере; без него — по названию в `items`. */
    load?: (query: string, signal: AbortSignal) => Promise<PickerItem[]>;
    loadRecent?: (ids: string[], signal: AbortSignal) => Promise<PickerItem[]>;
    minQuery?: number;
    limit?: number;
    /** Подсказка до ввода (серверный поиск). */
    hint?: string;
}

export interface ListPickerProps {
    items: readonly PickerItem[];
    selectedId: string;
    allLabel?: string;
    /** Пустая строка — «все». */
    onSelect: (item: PickerItem | null) => void;
    search?: PickerSearch;
}

const DEBOUNCE_MS = 250;

/** Список выбора внутри окна пилюли: «Все …», пункты, поиск по названию или на сервере. */
export function ListPicker({ items, selectedId, allLabel, onSelect, search }: ListPickerProps): JSX.Element {
    const [query, setQuery] = useState('');
    const [remote, setRemote] = useState<{ query: string; items: PickerItem[] | null; failed: boolean } | null>(null);
    const needle = query.trim();
    const load = search?.load;
    const minQuery = search?.minQuery ?? 2;

    useEffect(() => {
        if (load === undefined || needle.length < minQuery) {
            setRemote(null);

            return undefined;
        }
        const controller = new AbortController();
        setRemote({ query: needle, items: null, failed: false });
        const timer = window.setTimeout(() => {
            load(needle, controller.signal).then(
                (found) => setRemote({ query: needle, items: found, failed: false }),
                () => controller.signal.aborted || setRemote({ query: needle, items: [], failed: true }),
            );
        }, DEBOUNCE_MS);

        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
    }, [load, needle, minQuery]);

    const shown = useMemo((): readonly PickerItem[] | null => {
        if (load !== undefined) {
            return remote === null ? items : remote.items;
        }
        const lower = needle.toLowerCase();

        return lower === '' ? items : items.filter((item) => item.label.toLowerCase().includes(lower));
    }, [items, load, needle, remote]);

    const option = (item: PickerItem | null): JSX.Element => {
        const id = item?.id ?? '';
        const level = Math.min(item?.level ?? 1, 5);

        if (item?.selectable === false) {
            return <span key={id} className={cn('dropdown-header', level > 1 && `vf-ops-lvl-${level}`)}>{item.label}</span>;
        }

        return (
            <button
                key={id || '__all'}
                type="button"
                className={cn('dropdown-item', level > 1 && `vf-ops-lvl-${level}`)}
                aria-current={id === selectedId ? 'true' : undefined}
                disabled={item?.disabled}
                onClick={() => onSelect(item)}
            >
                <span className="flex-grow-1">{item?.label ?? allLabel}</span>
                {item?.hint && <span className="text-secondary small">{item.hint}</span>}
            </button>
        );
    };

    return (
        <>
            {search !== undefined && (
                <div className="vf-ops-pop__search">
                    <i className="ti ti-search" aria-hidden="true" />
                    <input
                        type="search"
                        className="form-control"
                        placeholder={search.placeholder}
                        aria-label={search.ariaLabel}
                        value={query}
                        onChange={(event) => setQuery(event.target.value)}
                    />
                </div>
            )}
            <div className="vf-ops-pop__list">
                {needle === '' && allLabel !== undefined && option(null)}
                {shown === null ? (
                    <div className="vf-ops-pop__empty" role="status">Ищем…</div>
                ) : remote?.failed ? (
                    <div className="vf-ops-pop__empty" role="status">Не удалось загрузить. Попробуйте ещё раз.</div>
                ) : shown.length === 0 && (needle !== '' || allLabel === undefined) ? (
                    <div className="vf-ops-pop__empty" role="status">{search?.emptyText}</div>
                ) : (
                    shown.map((item) => option(item))
                )}
                {load !== undefined && needle === '' && search?.hint && <div className="vf-ops-pop__empty">{search.hint}</div>}
            </div>
        </>
    );
}

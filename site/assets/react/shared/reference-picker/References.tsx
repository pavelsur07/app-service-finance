import { useState, useMemo, useSyncExternalStore } from 'react';
import type { Flow } from '@/dds_tree_rows.js';
import { treeFromFlat } from '@/dds_tree_rows.js';
import { ReferenceCell, ReferenceField } from './index';
import { Create } from './Create';
import { treeItems } from './sources';
import type { ReferenceItem } from './model';
import type { PickerItem } from '../filters/ListPicker';
import type { FilterPillProps } from '../filters/FilterPill';
import { searchCounterparties } from '../lib/searchCounterparties';

interface Base {
    value: string;
    placeholder: string;
    buttonProps?: FilterPillProps['buttonProps'];
    cell?: boolean;
}
export interface CategoryOption {
    id: string;
    name: string;
    parent_id: string | null;
    flow: Flow;
    selectable?: boolean;
}
interface Categories extends Base {
    categories: readonly CategoryOption[];
    direction: 'in' | 'out' | null;
    onChange: (id: string) => void;
    dialogLabel?: string;
    clearLabel?: string;
}
export function CategoryReference({ categories, direction, cell, clearLabel, ...props }: Categories): JSX.Element {
    const [all, setAll] = useState(false);
    const Field = cell ? ReferenceCell : ReferenceField;
    const pl = categories.some((i) => i.selectable !== undefined);
    const items = useMemo(() => {
        const flat = categories.map((i) => ({ ...i, parentId: i.parent_id }));
        if (pl) return flat.map((i) => ({ ...i, disabledReason: i.selectable === false ? 'Итоговая строка' : undefined }));
        return treeItems(
            treeFromFlat(flat),
            false,
            (leaf) => all || !direction || leaf.flow === 'both' || leaf.flow === direction,
        );
    }, [categories, direction, pl, all]);
    const current = categories.find((i) => i.id === props.value);
    return (
        <Field
            {...props}
            tree
            items={items}
            label={current?.name}
            dictionary={pl ? 'pl' : 'dds'}
            allLabel={clearLabel}
            top={
                direction && (
                    <button className="btn btn-link" type="button" onClick={() => setAll(!all)}>
                        {all ? 'Только подходящие' : 'Показать все направления'}
                    </button>
                )
            }
        />
    );
}

interface Directory extends Base {
    projects?: readonly ReferenceItem[];
    clearable?: boolean;
    valueLabel?: string | undefined;
    onChange?: (id: string) => void;
    onParty?: (item: PickerItem | null) => void;
    allowCreate?: boolean;
}
const listeners = new Set<() => void>();
const additions = new Map<string, ReferenceItem[]>();
const subscribe = (fn: () => void): (() => void) => {
    listeners.add(fn);
    return () => listeners.delete(fn);
};
export function DirectoryReference({
    projects,
    clearable = true,
    valueLabel,
    onParty,
    cell,
    allowCreate = true,
    ...props
}: Directory): JSX.Element {
    const Field = cell ? ReferenceCell : ReferenceField;
    const context =
        typeof document === 'undefined' ? undefined : document.querySelector<HTMLElement>('[data-page-company]')?.dataset;
    const dictionary = projects ? 'projects' : 'counterparties';
    const key = [context?.pageCompany, context?.pageUser, dictionary].join(':');
    const extra = useSyncExternalStore(
        subscribe,
        () => additions.get(key),
        () => undefined,
    );
    const token = projects ? context?.projectToken : context?.partyToken;
    const items: ReferenceItem[] = [
        ...(projects ?? (props.value ? [{ id: props.value, label: valueLabel ?? props.value, disabled: true }] : [])),
    ];
    for (const entry of extra ?? []) {
        if (entry.parentId) {
            const parent = items.findIndex((i) => i.id === entry.parentId);
            if (parent >= 0) items[parent] = { ...items[parent], disabled: true };
        }
        if (!items.some((i) => i.id === entry.id)) items.push(entry);
    }
    return (
        <Field
            {...props}
            items={items}
            dictionary={dictionary}
            tree={!!projects}
            allLabel={clearable ? props.placeholder : undefined}
            onSelect={onParty}
            search={
                projects
                    ? undefined
                    : {
                          placeholder: 'Название или ИНН',
                          ariaLabel: 'Найти контрагента',
                          emptyText: 'Контрагент не найден',
                          load: searchCounterparties,
                      }
            }
            create={
                token && allowCreate
                    ? (back, pick) => (
                          <Create
                              token={token}
                              project={!!projects}
                              items={items}
                              back={back}
                              pick={(item, parentId) => {
                                  additions.set(key, [...(extra ?? []), { ...item, parentId }]);
                                  listeners.forEach((fn) => fn());
                                  pick(item);
                              }}
                          />
                      )
                    : undefined
            }
        />
    );
}

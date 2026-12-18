import { useCallback, useMemo, useState } from 'react';
import { FilterPill } from '@/react/shared/filters/FilterPill';
import type { FilterPillProps } from '@/react/shared/filters/FilterPill';
import { CategoryTreePicker } from '@/react/shared/filters/CategoryTreePicker';
import { ListPicker } from '@/react/shared/filters/ListPicker';
import type { PickerItem } from '@/react/shared/filters/ListPicker';
import { clip } from '@/react/shared/format/clip';
import { treeFromFlat } from '@/dds_tree_rows.js';
import type { TreeLeaf, TreeNode } from '@/dds_tree_rows.js';
import { searchCounterparties } from '../../transactions-list/transactions.api';
import type { Flow, FormOptions } from './conditions';

/*
 * Поля-пикеры формы правила — пилюля с окном из shared/filters, как выбор контрагента на
 * «Продавцах в выписках». TODO(ds): поле-пикер формы вместо пилюли фильтра.
 */

type ButtonProps = FilterPillProps['buttonProps'];

export interface CategoryFieldProps {
    categories: FormOptions['categories'];
    value: string;
    placeholder: string;
    /** Направление по типу операции; null («Любое») — без фильтра. */
    direction: Flow | null;
    onChange: (id: string) => void;
    buttonProps?: ButtonProps;
}

/** Статья ДДС: дерево, группы только раскрываются, фильтр по направлению с «Показать все». */
export function CategoryField({ categories, value, placeholder, direction, onChange, buttonProps }: CategoryFieldProps): JSX.Element {
    const [showAll, setShowAll] = useState(false);
    const tree = useMemo((): TreeNode[] => {
        const flows = new Map(categories.map((c) => [c.id, c.flow]));
        const withFlow = (node: TreeNode): TreeNode => ('children' in node
            ? { ...node, children: node.children.map(withFlow) }
            : { ...node, flow: flows.get(node.id) ?? 'both' });

        return treeFromFlat(categories.map((c) => ({ id: c.id, name: c.name, parentId: c.parent_id }))).map(withFlow);
    }, [categories]);
    const flowOk = useCallback((leaf: TreeLeaf): boolean => showAll || direction === null || leaf.flow === 'both' || leaf.flow === direction, [showAll, direction]);
    const selected = categories.find((c) => c.id === value);

    return (
        <FilterPill label={selected ? clip(selected.name) : placeholder} active={selected !== undefined} dialogLabel="Выбор статьи ДДС" buttonProps={buttonProps}>
            {(close) => (
                <>
                    {direction !== null && (
                        <div className="dds-pop__meta">
                            <span>
                                {showAll ? 'Показаны все статьи.' : `Статьи для ${direction === 'in' ? 'притока' : 'оттока'}.`}{' '}
                                <button type="button" className="dds-link" onClick={() => setShowAll((v) => !v)}>{showAll ? 'Только подходящие' : 'Показать все'}</button>
                            </span>
                        </div>
                    )}
                    <CategoryTreePicker
                        tree={tree}
                        selectedId={value}
                        pickGroups={false}
                        flowOk={flowOk}
                        placeholder="Название статьи"
                        onSelect={(picked) => { close(); onChange(picked?.id ?? ''); }}
                    />
                </>
            )}
        </FilterPill>
    );
}

export interface CounterpartyFieldProps {
    value: string;
    /** Подпись выбранного (из ответа формы или выбора в окне). */
    valueLabel: string | undefined;
    placeholder: string;
    onChange: (item: PickerItem | null) => void;
    buttonProps?: ButtonProps;
}

/** Контрагент: поиск по названию или ИНН; выбранный (и архивный) — первым в списке. */
export function CounterpartyField({ value, valueLabel, placeholder, onChange, buttonProps }: CounterpartyFieldProps): JSX.Element {
    const label = value === '' ? undefined : (valueLabel ?? value);
    const items = useMemo((): PickerItem[] => (label === undefined ? [] : [{ id: value, label }]), [value, label]);

    return (
        <FilterPill label={label === undefined ? placeholder : clip(label)} active={label !== undefined} dialogLabel="Выбор контрагента" buttonProps={buttonProps}>
            {(close) => (
                <ListPicker
                    items={items}
                    selectedId={value}
                    allLabel={placeholder}
                    onSelect={(item) => { close(); onChange(item); }}
                    search={{
                        placeholder: 'Название или ИНН',
                        ariaLabel: 'Найти контрагента по названию или ИНН',
                        emptyText: 'Никого не нашли. Проверьте название или ИНН.',
                        hint: 'Начните вводить название или ИНН',
                        load: searchCounterparties,
                    }}
                />
            )}
        </FilterPill>
    );
}

export interface ProjectFieldProps {
    projects: FormOptions['projects'];
    value: string;
    placeholder: string;
    onChange: (id: string) => void;
    buttonProps?: ButtonProps;
}

/** Направление / проект: дерево списком, узлы с дочерними — заголовки без выбора. */
export function ProjectField({ projects, value, placeholder, onChange, buttonProps }: ProjectFieldProps): JSX.Element {
    const items = useMemo((): PickerItem[] => projects.map((p) => ({ id: p.id, label: p.name, level: p.level, selectable: !p.disabled })), [projects]);
    const selected = projects.find((p) => p.id === value);

    return (
        <FilterPill label={selected ? clip(selected.name) : placeholder} active={selected !== undefined} dialogLabel="Выбор проекта" buttonProps={buttonProps}>
            {(close) => (
                <ListPicker
                    items={items}
                    selectedId={value}
                    allLabel={placeholder}
                    onSelect={(item) => { close(); onChange(item?.id ?? ''); }}
                    search={{ placeholder: 'Название проекта', ariaLabel: 'Найти проект по названию', emptyText: 'Проект не найден. Проверьте название.' }}
                />
            )}
        </FilterPill>
    );
}

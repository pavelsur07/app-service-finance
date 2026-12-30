import { useCallback, useMemo, useState } from 'react';
import { FilterPill } from '@/react/shared/filters/FilterPill';
import type { FilterPillProps } from '@/react/shared/filters/FilterPill';
import { CategoryTreePicker } from '@/react/shared/filters/CategoryTreePicker';
import { ListPicker } from '@/react/shared/filters/ListPicker';
import type { PickerItem } from '@/react/shared/filters/ListPicker';
import { clip } from '@/react/shared/format/clip';
import { treeFromFlat } from '@/dds_tree_rows.js';
import type { Flow, TreeLeaf, TreeNode } from '@/dds_tree_rows.js';
import { searchCounterparties } from '@/react/shared/lib/searchCounterparties';

/*
 * Поля форм «Статья», «Контрагент», «Проект»: кнопка с окном выбора из shared/filters.
 * `wide` — поле во всю ширину с полной подписью, иначе пилюля с короткой.
 */

type ButtonProps = FilterPillProps['buttonProps'];

export interface CategoryOption {
    id: string;
    name: string;
    parent_id: string | null;
    flow: Flow;
}

export interface ProjectOption {
    id: string;
    name: string;
    level: number;
    /** Узел с дочерними — заголовок без выбора. */
    disabled: boolean;
}

const pillLabel = (text: string, wide: boolean): string => (wide ? text : clip(text));

export interface CategoryFieldProps {
    categories: readonly CategoryOption[];
    value: string;
    placeholder: string;
    /** Направление по типу операции; null («Любое») — без фильтра. */
    direction: 'in' | 'out' | null;
    onChange: (id: string) => void;
    buttonProps?: ButtonProps;
    wide?: boolean;
    dialogLabel?: string;
    /** Первая строка окна, снимающая выбор; без неё статью можно только заменить. */
    clearLabel?: string;
}

/** Статья: дерево, группы только раскрываются, фильтр по направлению с «Показать все». */
export function CategoryField({ categories, value, placeholder, direction, onChange, buttonProps, wide = false, dialogLabel = 'Выбор статьи ДДС', clearLabel }: CategoryFieldProps): JSX.Element {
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
        <FilterPill label={selected ? pillLabel(selected.name, wide) : placeholder} active={selected !== undefined} dialogLabel={dialogLabel} buttonProps={buttonProps} wide={wide}>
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
                        allLabel={clearLabel}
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
    wide?: boolean;
}

/** Контрагент: поиск по названию или ИНН; выбранный (и архивный) — первым в списке. */
export function CounterpartyField({ value, valueLabel, placeholder, onChange, buttonProps, wide = false }: CounterpartyFieldProps): JSX.Element {
    const label = value === '' ? undefined : (valueLabel ?? value);
    const items = useMemo((): PickerItem[] => (label === undefined ? [] : [{ id: value, label }]), [value, label]);

    return (
        <FilterPill label={label === undefined ? placeholder : pillLabel(label, wide)} active={label !== undefined} dialogLabel="Выбор контрагента" buttonProps={buttonProps} wide={wide}>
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
    projects: readonly ProjectOption[];
    value: string;
    placeholder: string;
    /** false — выбранный можно только заменить. */
    clearable?: boolean;
    onChange: (id: string) => void;
    buttonProps?: ButtonProps;
    wide?: boolean;
}

/** Направление / проект: дерево списком, узлы с дочерними — заголовки без выбора. */
export function ProjectField({ projects, value, placeholder, clearable = true, onChange, buttonProps, wide = false }: ProjectFieldProps): JSX.Element {
    const items = useMemo((): PickerItem[] => projects.map((p) => ({ id: p.id, label: p.name, level: p.level, selectable: !p.disabled })), [projects]);
    const selected = projects.find((p) => p.id === value);

    return (
        <FilterPill label={selected ? pillLabel(selected.name, wide) : placeholder} active={selected !== undefined} dialogLabel="Выбор проекта" buttonProps={buttonProps} wide={wide}>
            {(close) => (
                <ListPicker
                    items={items}
                    selectedId={value}
                    allLabel={clearable ? placeholder : undefined}
                    onSelect={(item) => { close(); onChange(item?.id ?? ''); }}
                    search={{ placeholder: 'Название проекта', ariaLabel: 'Найти проект по названию', emptyText: 'Проект не найден. Проверьте название.' }}
                />
            )}
        </FilterPill>
    );
}

import { useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import type { PickerItem } from './ListPicker';

export interface CheckListPickerProps {
    items: readonly PickerItem[];
    selectedIds: readonly string[];
    /** Выбранные id в порядке списка; пусто — фильтр снят. */
    onApply: (ids: string[]) => void;
    /** Дополнительный выбор под списком (режим совпадения) — применяется той же кнопкой. */
    children?: ReactNode;
    /** Для отчётов, где пустой выбор исключает все операции. */
    selectAll?: boolean;
}

/**
 * Окно пилюли с несколькими значениями: флажки, «Применить» и «Сбросить».
 * TODO(ds): листа DS для такого окна нет — собрано из `.vf-ops-pop__list`, как на Twig-страницах.
 */
export function CheckListPicker({ items, selectedIds, onApply, children, selectAll }: CheckListPickerProps): JSX.Element {
    const [draft, setDraft] = useState<ReadonlySet<string>>(() => new Set(selectedIds));
    const toggle = (id: string): void => {
        const next = new Set(draft);
        if (!next.delete(id)) {
            next.add(id);
        }
        setDraft(next);
    };
    const submit = (event: FormEvent<HTMLFormElement>): void => {
        event.preventDefault();
        onApply(items.filter((item) => draft.has(item.id)).map((item) => item.id));
    };

    return (
        <form onSubmit={submit}>
            <div className="vf-ops-pop__list">
                {items.map((item) => (
                    <label key={item.id} className="dropdown-item">
                        <input className="form-check-input m-0" type="checkbox" checked={draft.has(item.id)} onChange={() => toggle(item.id)} />
                        {item.label}
                    </label>
                ))}
            </div>
            {children}
            <div className="vf-ops-pop__footer">
                {selectAll ? (
                    <button type="button" className="btn btn-link" onClick={() => setDraft(new Set(items.map((item) => item.id)))}>Выбрать все</button>
                ) : selectedIds.length > 0 && (
                    <button type="button" className="btn btn-link" onClick={() => onApply([])}>Сбросить</button>
                )}
                <button type="submit" className="btn btn-primary btn-sm">Применить</button>
            </div>
        </form>
    );
}

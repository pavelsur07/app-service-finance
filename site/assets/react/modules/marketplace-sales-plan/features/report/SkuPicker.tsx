import { useState } from 'react';
import type { FormEvent } from 'react';
import { useResource } from '@/react/shared/lib/useResource';
import type { SalesPlanPageProps } from '../../shared/types';
import type { SkuOption } from './report.types';

export interface SkuPickerProps {
    /** Варианты под период и маркетплейс отчёта; грузятся при открытии окна. */
    url: string;
    selected: readonly string[];
    max: number;
    channelLabels: SalesPlanPageProps['channelLabels'];
    onApply: (skus: string[]) => void;
}

/** SKU бывают тысячи: в списке — первые найденные, остальные — поиском. */
const SHOWN = 200;

/** Окно пилюли «SKU»: поиск, флажки, «Применить». */
export function SkuPicker({ url, selected, max, channelLabels, onApply }: SkuPickerProps): JSX.Element {
    const { data, error, reload } = useResource<{ items: SkuOption[] }>(url);
    const [draft, setDraft] = useState<ReadonlySet<string>>(() => new Set(selected));
    const [query, setQuery] = useState('');
    const needle = query.trim().toLowerCase();
    // Выбранные — первыми: иначе за пределом SHOWN их не увидеть и не снять.
    const items = data?.items ?? [];
    const ordered = [...items.filter((item) => selected.includes(item.value)), ...items.filter((item) => !selected.includes(item.value))];
    const found = ordered.filter((item) => needle === '' || [item.sku, item.supplier_sku, item.name].some((value) => value?.toLowerCase().includes(needle)));
    const toggle = (value: string): void => {
        const next = new Set(draft);
        if (!next.delete(value)) {
            next.add(value);
        }
        setDraft(next);
    };
    const submit = (event: FormEvent<HTMLFormElement>): void => {
        event.preventDefault();
        if (draft.size <= max) {
            onApply([...draft]);
        }
    };

    return (
        <form onSubmit={submit}>
            <div className="vf-ops-pop__search">
                <i className="ti ti-search" aria-hidden="true" />
                <input type="search" className="form-control" placeholder="SKU, артикул, название" aria-label="Найти SKU" value={query} onChange={(event) => setQuery(event.target.value)} />
            </div>
            <div className="vf-ops-pop__list">
                {data === null && error === null && <div className="vf-ops-pop__empty" role="status">Загрузка…</div>}
                {error !== null && (
                    <div className="vf-ops-pop__empty" role="alert">
                        {error} <button type="button" className="btn btn-link p-0" onClick={reload}>Повторить</button>
                    </div>
                )}
                {data !== null && found.length === 0 && <div className="vf-ops-pop__empty" role="status">SKU не найдены</div>}
                {found.slice(0, SHOWN).map((item) => (
                    <label key={item.value} className="dropdown-item">
                        <input className="form-check-input m-0" type="checkbox" checked={draft.has(item.value)} onChange={() => toggle(item.value)} />
                        <span className="text-wrap">
                            {[channelLabels[item.channel] ?? item.channel, item.sku, item.supplier_sku ?? ''].filter((part) => part !== '').join(' · ')}
                            {item.name && <span className="d-block small text-secondary">{item.name}</span>}
                        </span>
                    </label>
                ))}
                {found.length > SHOWN && <div className="vf-ops-pop__empty">Показаны первые {SHOWN}. Остальные найдёт поиск.</div>}
            </div>
            {draft.size > max && <div className="small text-danger px-3 pb-2" role="alert">Не больше {max} SKU.</div>}
            <div className="vf-ops-pop__footer">
                {selected.length > 0 && <button type="button" className="btn btn-link" onClick={() => onApply([])}>Сбросить</button>}
                <button type="submit" className="btn btn-primary btn-sm" disabled={data === null || draft.size > max}>Применить</button>
            </div>
        </form>
    );
}

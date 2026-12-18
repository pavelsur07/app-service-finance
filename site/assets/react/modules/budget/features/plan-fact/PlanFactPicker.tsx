import { useLayoutEffect, useRef, useState } from 'react';
import type { CSSProperties } from 'react';
import { FilterPill } from '@/react/shared/filters/FilterPill';
import { explicitIds, selectedQuery, selectionRows } from './plan-fact';
import type { FilterOption } from './plan-fact.types';

interface PickerProps {
    label: string;
    value: string;
    options: FilterOption[];
    onApply: (ids: string[]) => void;
    project?: boolean;
}

function PickerContents({ label, options, onApply, project }: PickerProps): JSX.Element {
    const [selected, setSelected] = useState<ReadonlySet<string>>(
        () => new Set(explicitIds(selectionRows(options, new Set(options.filter((o) => o.selected).map((o) => o.id))))),
    );
    const formRef = useRef<HTMLFormElement>(null);
    // Ограничиваем окно фактической шириной панели, в том числе при длинных фильтрах.
    useLayoutEffect(() => {
        const menu = formRef.current?.closest<HTMLElement>('.dropdown-menu');
        const bar = formRef.current?.closest<HTMLElement>('.vf-pf-bar');
        if (!menu || !bar) return;
        const position = (): void => {
            const bounds = bar.getBoundingClientRect();
            const left = Math.max(bounds.left, 8);
            const right = Math.min(bounds.right, window.innerWidth - 8);
            menu.style.maxWidth = `${Math.max(0, right - left)}px`;
            menu.style.left = '0px';
            const rect = menu.getBoundingClientRect();
            menu.style.left = `${Math.max(left - rect.left, Math.min(0, right - rect.right))}px`;
        };
        position();
        window.addEventListener('resize', position);
        return () => window.removeEventListener('resize', position);
    }, []);
    const rows = selectionRows(options, selected);
    const setAll = (): void =>
        setSelected(new Set(explicitIds(selectionRows(options, new Set(options.map((o) => o.id))))));
    const toggle = (id: string, checked: boolean): void => {
        const updated = new Set(selected);
        if (checked) updated.add(id);
        else updated.delete(id);
        setSelected(new Set(explicitIds(selectionRows(options, updated))));
    };
    const none = !rows.some((row) => row.checked);
    return (
        <form
            ref={formRef}
            className="p-2"
            onSubmit={(event) => {
                event.preventDefault();
                if (!none) onApply(selectedQuery(rows));
            }}
        >
            <div className="vf-pf-pick__head">
                <span>{label}</span>
                <span>
                    <button type="button" className="btn btn-link btn-sm p-0" onClick={setAll}>
                        все
                    </button>{' '}
                    /{' '}
                    <button type="button" className="btn btn-link btn-sm p-0" onClick={() => setSelected(new Set())}>
                        ни одной
                    </button>
                </span>
            </div>
            <fieldset className="vf-pf-pick__list">
                <legend className="visually-hidden">{label}</legend>
                {rows.map(({ option, checked, implied }) => (
                    <label
                        key={option.id}
                        className="form-check vf-pf-pick__option"
                        style={{ '--vf-pick-level': (option.level ?? 1) - 1 } as CSSProperties}
                    >
                        <input
                            className="form-check-input"
                            type="checkbox"
                            checked={checked}
                            disabled={implied}
                            onChange={(event) => toggle(option.id, event.target.checked)}
                        />
                        <span className="form-check-label">
                            {option.name}
                            {option.system && ' (включая «Не задано»)'}
                        </span>
                    </label>
                ))}
            </fieldset>
            {project && <div className="vf-pf-pick__note">Проект выбирается включая вложенные.</div>}
            <div className="vf-pf-pick__foot">
                <span className="vf-pf-pick__hint">{none && 'Выберите хотя бы одно значение.'}</span>
                <button type="submit" className="btn btn-primary btn-sm" disabled={none}>
                    Применить
                </button>
            </div>
        </form>
    );
}

export function PlanFactPicker(props: PickerProps): JSX.Element {
    return (
        <FilterPill label={`${props.label}: ${props.value}`} active={props.value !== 'Все'} dialogLabel={props.label}>
            {(close) => (
                <PickerContents
                    {...props}
                    onApply={(ids) => {
                        close();
                        props.onApply(ids);
                    }}
                />
            )}
        </FilterPill>
    );
}

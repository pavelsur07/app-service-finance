import { ReferencePill } from '@/react/shared/reference-picker';
import type { ReferenceItem } from '@/react/shared/reference-picker/model';
import type { BudgetPair } from './budget-grid.types';
import type { BudgetSlice } from './slice';
import { centerOptions, projectTree } from './slice';
import styles from './BudgetGrid.module.css';

export interface BudgetSlicePillsProps {
    pairs: BudgetPair[];
    slice: BudgetSlice;
    onChange: (slice: BudgetSlice) => void;
}

interface PillProps {
    title: string;
    allLabel: string;
    options: ReferenceItem[];
    value: string | null;
    onSelect: (value: string | null) => void;
    dataAttr: string;
}

function Pill({ title, allLabel, options, value, onSelect, dataAttr }: PillProps): JSX.Element {
    const current = value === null ? allLabel : options.find((option) => option.id === value)?.name ?? allLabel;
    return (
        <div data-budget-dropdown={dataAttr}>
            <ReferencePill
                tree={dataAttr === 'project'}
                items={options}
                label={title + ': ' + current}
                value={value ?? ''}
                allLabel={allLabel}
                onChange={(id) => {
                    const next = id || null;
                    if (next !== value) onSelect(next);
                }}
            />
        </div>
    );
}

/**
 * Фильтр разреза (BUDGET-SPEC §5, ref 10): пилюли «Проект» и «ЦФО»; выбранное значение одного
 * измерения ограничивает список другого активными парами; «все» — режим просмотра суммы.
 */
export function BudgetSlicePills({ pairs, slice, onChange }: BudgetSlicePillsProps): JSX.Element {
    return (
        <div className="d-flex flex-wrap align-items-center gap-2" data-budget-slice>
            <span className={styles.sliceLabel}>Разрез</span>
            <Pill
                dataAttr="project"
                title="Проект"
                allLabel="Все проекты"
                options={projectTree(pairs, slice.center)}
                value={slice.project}
                onSelect={(project) => onChange({ ...slice, project })}
            />
            <Pill
                dataAttr="center"
                title="ЦФО"
                allLabel="Все ЦФО"
                options={centerOptions(pairs, slice.project)}
                value={slice.center}
                onSelect={(center) => onChange({ ...slice, center })}
            />
        </div>
    );
}

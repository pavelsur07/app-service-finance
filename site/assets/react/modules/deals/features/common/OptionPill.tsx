import { FilterPill } from '@/react/shared/filters/FilterPill';
import { ListPicker } from '@/react/shared/filters/ListPicker';
import type { Option } from '../deals-list/deals.types';
import { optionLabel } from '../deals-list/filters';
interface OptionPillProps {
    name: string;
    allLabel: string;
    options: readonly Option[];
    value: string;
    onSelect: (id: string) => void;
}

export function OptionPill({ name, allLabel, options, value, onSelect }: OptionPillProps): JSX.Element {
    return (
        <FilterPill
            label={value ? `${name}: ${optionLabel(options, value)}` : name}
            active={value !== ''}
            dialogLabel={`Фильтр: ${name.toLowerCase()}`}
            popClassName="vf-ops-pop--sm"
        >
            {(close) => (
                <ListPicker
                    items={options}
                    selectedId={value}
                    allLabel={allLabel}
                    onSelect={(item) => {
                        close();
                        onSelect(item?.id ?? '');
                    }}
                />
            )}
        </FilterPill>
    );
}

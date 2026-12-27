import { SearchBox } from '@/react/shared/filters/SearchBox';
import { PeriodFilter } from '@/react/shared/period/PeriodFilter';
import { ProductPills } from '../../shared/ProductPills';
import type { PlanPageProps } from './plan.types';
import { monthRange, shiftMonth } from './state';
import type { PlanState } from './state';

export interface PlanFilterBarProps {
    page: PlanPageProps;
    state: PlanState;
    month: string;
    onChange: (patch: Partial<PlanState>) => void;
}

/** Строка фильтров, как у «Операций ДДС»: применяются сразу, без перезагрузки страницы. */
export function PlanFilterBar({ page, state, month, onChange }: PlanFilterBarProps): JSX.Element {
    // План ставят вперёд, поэтому следующий месяц — рядом с текущим.
    const presets = [['Этот месяц', 0], ['Следующий месяц', 1], ['Прошлый месяц', -1]] as const;

    return (
        <div className="vf-ops-filterbar d-print-none">
            <div className="vf-ops-filterbar__row">
                <SearchBox key={state.q} value={state.q} placeholder="SKU, артикул, название" ariaLabel="Поиск по SKU, артикулу и названию" onSubmit={(q) => onChange({ q })} />
                <PeriodFilter
                    mode="month"
                    {...monthRange(month)}
                    presets={presets.map(([label, delta]) => ({ label, ...monthRange(shiftMonth(page.defaultMonth, delta)) }))}
                    onChange={(from) => onChange({ month: from.slice(0, 7) })}
                />
                <ProductPills
                    channel={state.channel}
                    selectedTags={state.tags}
                    channelLabels={page.channelLabels}
                    tags={page.tags}
                    onChannel={(channel) => onChange({ channel })}
                    onTags={(tags) => onChange({ tags })}
                />
            </div>
        </div>
    );
}

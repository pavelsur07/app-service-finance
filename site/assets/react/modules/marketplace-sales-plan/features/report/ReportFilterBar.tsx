import { FilterPill } from '@/react/shared/filters/FilterPill';
import { SearchBox } from '@/react/shared/filters/SearchBox';
import { navClick } from '@/react/shared/lib/navClick';
import { PeriodFilter } from '@/react/shared/period/PeriodFilter';
import { buildPeriodPresets } from '@/react/shared/period/periodPresets';
import { ProductPills } from '../../shared/ProductPills';
import type { ReportPageProps } from './report.types';
import { SkuPicker } from './SkuPicker';
import { STEPS, VIEWS } from './state';
import type { Period, ReportState } from './state';

export interface ReportFilterBarProps {
    page: ReportPageProps;
    state: ReportState;
    period: Period;
    skusUrl: string;
    onChange: (patch: Partial<ReportState>) => void;
    hrefWith: (patch: Partial<ReportState>) => string;
}

/** Строка фильтров, как у «Операций ДДС»: применяются сразу, без перезагрузки страницы. */
export function ReportFilterBar({ page, state, period, skusUrl, onChange, hrefWith }: ReportFilterBarProps): JSX.Element {
    // План — на месяц целиком, а общий «Этот месяц» — по сегодня.
    const presets = [{ label: 'Месяц целиком', from: page.defaultFrom, to: page.defaultTo }, ...buildPeriodPresets()];

    return (
        <div className="vf-ops-filterbar d-print-none">
            <div className="vf-ops-filterbar__row">
                <SearchBox key={state.q} value={state.q} placeholder="SKU, артикул, название" ariaLabel="Поиск по SKU, артикулу и названию" onSubmit={(q) => onChange({ q })} />
                <PeriodFilter from={period.from} to={period.to} presets={presets} maxDays={page.maxDays} onChange={(from, to) => onChange({ from, to })} />
                <Segment label="Вид отчёта" items={VIEWS} current={state.view} hrefFor={(view) => hrefWith({ view })} onSelect={(view) => onChange({ view })} />
                {state.view === 'dynamics' && (
                    <Segment label="Шаг динамики" items={STEPS} current={state.step} hrefFor={(step) => hrefWith({ step })} onSelect={(step) => onChange({ step })} />
                )}
                <ProductPills
                    channel={state.channel}
                    selectedTags={state.tags}
                    channelLabels={page.channelLabels}
                    tags={page.tags}
                    onChannel={(channel) => onChange({ channel })}
                    onTags={(tags) => onChange({ tags })}
                />
                <FilterPill label={state.skus.length > 0 ? `SKU: ${state.skus.length}` : 'SKU'} active={state.skus.length > 0} dialogLabel="Фильтр по SKU">
                    {(close) => (
                        <SkuPicker
                            url={skusUrl}
                            selected={state.skus}
                            max={page.maxSkus}
                            channelLabels={page.channelLabels}
                            onApply={(skus) => { close(); onChange({ skus }); }}
                        />
                    )}
                </FilterPill>
            </div>
        </div>
    );
}

interface SegmentProps<T extends string> {
    label: string;
    items: readonly { id: T; label: string }[];
    current: T;
    hrefFor: (id: T) => string;
    onSelect: (id: T) => void;
}

function Segment<T extends string>({ label, items, current, hrefFor, onSelect }: SegmentProps<T>): JSX.Element {
    return (
        <div className="vf-ops-seg" role="group" aria-label={label}>
            {items.map(({ id, label: text }) => (
                <a key={id} href={hrefFor(id)} className={id === current ? 'active' : undefined} aria-current={id === current ? 'true' : undefined} onClick={navClick(() => onSelect(id))}>{text}</a>
            ))}
        </div>
    );
}

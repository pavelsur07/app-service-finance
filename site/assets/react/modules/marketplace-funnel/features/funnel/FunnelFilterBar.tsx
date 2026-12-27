import { FilterPill } from '@/react/shared/filters/FilterPill';
import { ListPicker } from '@/react/shared/filters/ListPicker';
import { SearchBox } from '@/react/shared/filters/SearchBox';
import { navClick } from '@/react/shared/lib/navClick';
import { PeriodFilter } from '@/react/shared/period/PeriodFilter';
import type { FunnelLabels } from './funnel.types';
import type { FunnelState, Period } from './state';

/** Предел периода у сервера — `FunnelReportBuilder::MAX_DAYS`. */
const MAX_DAYS = 366;

export interface FunnelFilterBarProps extends FunnelLabels {
    state: FunnelState;
    period: Period;
    /** Каналы и источники компании — из отчёта; выбор показан, когда есть из чего выбирать. */
    channels: readonly string[];
    sources: readonly string[];
    onChange: (patch: Partial<FunnelState>) => void;
    hrefWith: (patch: Partial<FunnelState>) => string;
}

/** Строка фильтров, как у «Операций ДДС»: применяются сразу, без перезагрузки страницы. */
export function FunnelFilterBar({ state, period, channels, sources, channelLabels, sourceLabels, onChange, hrefWith }: FunnelFilterBarProps): JSX.Element {
    return (
        <div className="vf-ops-filterbar d-print-none">
            <div className="vf-ops-filterbar__row">
                <SearchBox key={state.q} value={state.q} placeholder="SKU, артикул, название" ariaLabel="Поиск по SKU, артикулу и названию" onSubmit={(q) => onChange({ q })} />
                <PeriodFilter from={period.from} to={period.to} maxDays={MAX_DAYS} onChange={(from, to) => onChange({ from, to })} />
                {sources.includes('search') && (
                    <div className="vf-ops-seg" role="group" aria-label="Источник переходов">
                        {Object.entries(sourceLabels).map(([source, label]) => (
                            <a
                                key={source}
                                href={hrefWith({ source })}
                                className={source === state.source ? 'active' : undefined}
                                aria-current={source === state.source ? 'true' : undefined}
                                onClick={navClick(() => onChange({ source }))}
                            >
                                {label}
                            </a>
                        ))}
                    </div>
                )}
                {channels.length > 1 && (
                    <FilterPill
                        label={state.channel ? `Маркетплейс: ${channelLabels[state.channel] ?? state.channel}` : 'Маркетплейс'}
                        active={state.channel !== ''}
                        dialogLabel="Фильтр по маркетплейсу"
                        popClassName="vf-ops-pop--sm"
                    >
                        {(close) => (
                            <ListPicker
                                items={channels.map((channel) => ({ id: channel, label: channelLabels[channel] ?? channel }))}
                                selectedId={state.channel}
                                allLabel="Все маркетплейсы"
                                onSelect={(item) => { close(); onChange({ channel: item?.id ?? '' }); }}
                            />
                        )}
                    </FilterPill>
                )}
            </div>
        </div>
    );
}

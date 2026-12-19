import { useState } from 'react';
import { CheckListPicker } from '@/react/shared/filters/CheckListPicker';
import { FilterPill } from '@/react/shared/filters/FilterPill';
import { ListPicker } from '@/react/shared/filters/ListPicker';
import type { PickerItem } from '@/react/shared/filters/ListPicker';
import { SearchBox } from '@/react/shared/filters/SearchBox';
import { clip } from '@/react/shared/format/clip';
import { navClick } from '@/react/shared/lib/navClick';
import { PeriodFilter } from '@/react/shared/period/PeriodFilter';
import { categoryLabel, connectionItems, connectionLabel, hasUnnamedConnections, tagsLabel } from './state';
import type { FilterRefs, GroupBy, Period, ReportState } from './state';
import type { ConnectionLabels } from './sku-economics.types';

export interface SkuFilterBarProps {
    state: ReportState;
    period: Period;
    refs: FilterRefs;
    /** Каналы и кабинеты с витриной — из отчёта; пилюля — при двух и больше. */
    channels: readonly string[];
    connections: readonly string[];
    /** Подписи кабинетов из отчёта; id в интерфейсе не показывается. */
    connectionLabels: ConnectionLabels;
    /** Страница «Подключения» — задать названия кабинетов. */
    connectionsHref: string;
    onChange: (patch: Partial<ReportState>) => void;
    hrefWith: (patch: Partial<ReportState>) => string;
}

const toItems = (refs: readonly { id: string; name: string }[]): PickerItem[] => refs.map((ref) => ({ id: ref.id, label: ref.name }));

/**
 * Строка фильтров отчёта, как `marketplace_economics/_filters.html.twig`: пресеты периода и сегмент
 * вида, диапазон дат и поиск, пилюли и переключатель разнесения.
 */
export function SkuFilterBar({ state, period, refs, channels, connections, connectionLabels, connectionsHref, onChange, hrefWith }: SkuFilterBarProps): JSX.Element {
    const groups: { value: GroupBy; label: string }[] = [
        { value: '', label: 'По SKU' },
        ...(refs.categories.length > 0 ? [{ value: 'category' as const, label: 'По категориям' }] : []),
        ...(refs.tags.length > 0 ? [{ value: 'tag' as const, label: 'По тегам' }] : []),
    ];
    const channelName = refs.channelLabels[state.channel] ?? state.channel;
    const hasPills = channels.length > 1 || connections.length > 1 || refs.categories.length > 0 || refs.tags.length > 0;

    return (
        <div className="vf-card-bar d-print-none" data-economics-filters>
            {/* Ряды заданы явно: пресеты с сегментом вида и диапазон дат вместе на 1440 не помещаются. */}
            <PeriodFilter
                from={period.from}
                to={period.to}
                onChange={(from, to) => onChange({ from, to })}
                layout={(presets, range) => (
                    <>
                        <div className="vf-card-bar__row">
                            {presets}
                            {groups.length > 1 && (
                                <div className="vf-seg ms-lg-auto" role="group" aria-label="Группировка">
                                    {groups.map((option) => (
                                        <a
                                            key={option.value}
                                            href={hrefWith({ group: option.value })}
                                            className={option.value === state.group ? 'active' : undefined}
                                            aria-current={option.value === state.group ? 'true' : undefined}
                                            onClick={navClick(() => onChange({ group: option.value }))}
                                        >
                                            {option.label}
                                        </a>
                                    ))}
                                </div>
                            )}
                        </div>
                        <div className="vf-card-bar__row">
                            {range}
                            <SearchBox
                                key={state.q}
                                value={state.q}
                                placeholder="SKU, артикул, название"
                                ariaLabel="Поиск по SKU, артикулу и названию"
                                onSubmit={(q) => onChange({ q })}
                            />
                        </div>
                    </>
                )}
            />

            <div className="vf-card-bar__row">
                {hasPills && <span className="vf-caps-label">Фильтры</span>}

                {channels.length > 1 && (
                    <FilterPill label={state.channel ? `Канал: ${channelName}` : 'Канал'} active={state.channel !== ''} dialogLabel="Фильтр по каналу" popClassName="vf-ops-pop--sm">
                        {(close) => (
                            <ListPicker
                                items={channels.map((value) => ({ id: value, label: refs.channelLabels[value] ?? value }))}
                                selectedId={state.channel}
                                allLabel="Все каналы"
                                onSelect={(item) => { close(); onChange({ channel: item?.id ?? '' }); }}
                            />
                        )}
                    </FilterPill>
                )}

                {connections.length > 1 && (
                    <FilterPill label={state.connection ? `Кабинет: ${clip(connectionLabel(state.connection, connectionLabels))}` : 'Кабинет'} active={state.connection !== ''} dialogLabel="Фильтр по кабинету" popClassName="vf-ops-pop--sm">
                        {(close) => (
                            <>
                                <ListPicker
                                    items={connectionItems(connections, connectionLabels)}
                                    selectedId={state.connection}
                                    allLabel="Все кабинеты"
                                    onSelect={(item) => { close(); onChange({ connection: item?.id ?? '' }); }}
                                />
                                {hasUnnamedConnections(connections, connectionLabels) && (
                                    <>
                                        <div className="dropdown-divider" />
                                        <a className="dropdown-item text-secondary" href={connectionsHref}>Задать названия кабинетов</a>
                                    </>
                                )}
                            </>
                        )}
                    </FilterPill>
                )}

                {refs.categories.length > 0 && (
                    <FilterPill label={categoryLabel(state, refs.categories) || 'Категория'} active={state.category.length > 0} dialogLabel="Фильтр по категории" popClassName="vf-ops-pop--sm">
                        {(close) => (
                            <CheckListPicker
                                items={[{ id: 'none', label: 'Без категории' }, ...toItems(refs.categories)]}
                                selectedIds={state.category}
                                onApply={(category) => { close(); onChange({ category }); }}
                            />
                        )}
                    </FilterPill>
                )}

                {refs.tags.length > 0 && (
                    <FilterPill label={tagsLabel(state, refs.tags) || 'Теги'} active={state.tags.length > 0} dialogLabel="Фильтр по тегам" popClassName="vf-ops-pop--sm">
                        {(close) => (
                            <TagsPicker
                                items={toItems(refs.tags)}
                                selectedIds={state.tags}
                                matchAll={state.tagsAll}
                                onApply={(tags, tagsAll) => { close(); onChange({ tags, tagsAll: tags.length > 0 && tagsAll }); }}
                            />
                        )}
                    </FilterPill>
                )}

                <div className="vf-card-bar__spacer" />

                {/* Разнесение — вид отчёта: применяется сразу и в «Применено» не попадает. */}
                <label className="form-check form-switch">
                    <input className="form-check-input" type="checkbox" role="switch" checked={state.alloc} onChange={(event) => onChange({ alloc: event.target.checked })} />
                    <span className="form-check-label">Разнести затраты без товара</span>
                </label>
            </div>
        </div>
    );
}

interface TagsPickerProps {
    items: readonly PickerItem[];
    selectedIds: readonly string[];
    matchAll: boolean;
    onApply: (ids: string[], matchAll: boolean) => void;
}

/** Теги и режим совпадения: оба применяются одной кнопкой. */
function TagsPicker({ items, selectedIds, matchAll, onApply }: TagsPickerProps): JSX.Element {
    const [all, setAll] = useState(matchAll);

    return (
        <CheckListPicker items={items} selectedIds={selectedIds} onApply={(ids) => onApply(ids, all)}>
            <div className="vf-ops-pop__body me-pop-mode" role="radiogroup" aria-label="Совпадение тегов">
                <label className="form-check mb-0">
                    <input className="form-check-input" type="radio" name="tags_mode" checked={!all} onChange={() => setAll(false)} />
                    <span className="form-check-label">Любой из выбранных</span>
                </label>
                <label className="form-check mb-0">
                    <input className="form-check-input" type="radio" name="tags_mode" checked={all} onChange={() => setAll(true)} />
                    <span className="form-check-label">Все выбранные сразу</span>
                </label>
            </div>
        </CheckListPicker>
    );
}

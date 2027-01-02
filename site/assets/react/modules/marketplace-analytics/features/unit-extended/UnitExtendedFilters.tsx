import { TagPill } from '@/react/shared/filters/TagPill';
import React from 'react';
import { PeriodFilter } from '@/react/shared/period/PeriodFilter';
import type { ListingTag, MarketplaceOption } from './unitExtended.types';

interface UnitExtendedFiltersProps {
    marketplaces: MarketplaceOption[];
    marketplace: string;
    dateFrom: string;
    dateTo: string;
    tags: ListingTag[];
    selectedTagIds: string[];
    tagsMatchAll: boolean;
    onMarketplaceChange: (mp: string) => void;
    onDateRangeChange: (from: string, to: string) => void;
    onTagsChange: (ids: string[], all: boolean) => void;
}

const UnitExtendedFilters: React.FC<UnitExtendedFiltersProps> = ({
    marketplaces,
    marketplace,
    dateFrom,
    dateTo,
    tags,
    selectedTagIds,
    tagsMatchAll,
    onMarketplaceChange,
    onDateRangeChange,
    onTagsChange,
}) => (
    <>
        {/* Период — как фильтр «Транзакции ДДС»: пресеты DS и одно окно «Дата с / по». */}
        <div className="d-flex flex-wrap align-items-center gap-3 mb-3">
            <select
                className="form-select w-auto"
                value={marketplace}
                aria-label="Маркетплейс"
                onChange={(e) => onMarketplaceChange(e.target.value)}
            >
                {marketplaces.map((mp) => (
                    <option key={mp.value} value={mp.value}>
                        {mp.label}
                    </option>
                ))}
            </select>
            <PeriodFilter from={dateFrom} to={dateTo} onChange={onDateRangeChange} />
        </div>

        {tags.length > 0 && (
            <div className="d-flex align-items-center gap-2 flex-wrap mb-3">
                <TagPill
                    label={selectedTagIds.length ? `Теги: ${tagsMatchAll && selectedTagIds.length > 1 ? 'все ' : ''}${selectedTagIds.length}` : 'Теги'}
                    items={tags}
                    selectedIds={selectedTagIds}
                    matchAll={tagsMatchAll}
                    onApply={onTagsChange}
                />
            </div>
        )}
    </>
);

export default UnitExtendedFilters;

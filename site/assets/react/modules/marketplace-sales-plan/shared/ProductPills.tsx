import { CheckListPicker } from '@/react/shared/filters/CheckListPicker';
import { FilterPill } from '@/react/shared/filters/FilterPill';
import { ListPicker } from '@/react/shared/filters/ListPicker';
import type { SalesPlanPageProps } from './types';

export interface ProductPillsProps {
    channel: string;
    selectedTags: string[];
    channelLabels: SalesPlanPageProps['channelLabels'];
    tags: SalesPlanPageProps['tags'];
    onChannel: (channel: string) => void;
    onTags: (tags: string[]) => void;
}

/** Пилюли отбора товаров, общие для обеих вкладок: маркетплейс и теги (любой из выбранных). */
export function ProductPills({ channel, selectedTags, channelLabels, tags, onChannel, onTags }: ProductPillsProps): JSX.Element {
    return (
        <>
            <FilterPill
                label={channel ? `Маркетплейс: ${channelLabels[channel] ?? channel}` : 'Маркетплейс'}
                active={channel !== ''}
                dialogLabel="Фильтр по маркетплейсу"
                popClassName="vf-ops-pop--sm"
            >
                {(close) => (
                    <ListPicker
                        items={Object.entries(channelLabels).map(([id, label]) => ({ id, label }))}
                        selectedId={channel}
                        allLabel="Все маркетплейсы"
                        onSelect={(item) => { close(); onChannel(item?.id ?? ''); }}
                    />
                )}
            </FilterPill>
            {tags.length > 0 && (
                <FilterPill
                    label={selectedTags.length > 0 ? `Теги: ${selectedTags.length}` : 'Теги'}
                    active={selectedTags.length > 0}
                    dialogLabel="Фильтр по тегам"
                >
                    {(close) => (
                        <CheckListPicker
                            items={tags.map(({ id, name }) => ({ id, label: name }))}
                            selectedIds={selectedTags}
                            onApply={(ids) => { close(); onTags(ids); }}
                        />
                    )}
                </FilterPill>
            )}
        </>
    );
}

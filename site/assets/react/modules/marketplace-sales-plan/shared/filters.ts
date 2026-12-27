import { clip } from '@/react/shared/format/clip';
import type { SalesPlanPageProps } from './types';

/** Отбор товаров, общий для обеих вкладок. */
export interface ProductState {
    channel: string;
    q: string;
    tags: string[];
}

export interface Chip<S> {
    label: string;
    /** Что вернуть в состояние, чтобы снять фильтр. */
    clear: Partial<S>;
}

/** «Применено» по отбору товаров; период и месяц видны на своих кнопках. */
export function productChips({ channel, q, tags }: ProductState, page: Pick<SalesPlanPageProps, 'channelLabels' | 'tags'>): Chip<ProductState>[] {
    const chips: Chip<ProductState>[] = [];
    if (q !== '') {
        chips.push({ label: `Поиск: ${clip(q)}`, clear: { q: '' } });
    }
    if (channel !== '') {
        chips.push({ label: `Маркетплейс: ${page.channelLabels[channel] ?? channel}`, clear: { channel: '' } });
    }
    for (const id of tags) {
        chips.push({ label: `Тег: ${page.tags.find((tag) => tag.id === id)?.name ?? 'удалён'}`, clear: { tags: tags.filter((other) => other !== id) } });
    }

    return chips;
}

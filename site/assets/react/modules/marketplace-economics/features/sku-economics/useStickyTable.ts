import { useEffect, useRef } from 'react';
import type { RefObject } from 'react';
import { stickyTable } from '@/sticky_table.js';

/**
 * Закреплённая шапка и нижняя полоса прокрутки (`assets/sticky_table.js`) для таблицы острова.
 * Шапка копируется один раз, поэтому `headKey` меняется вместе с её содержимым: колонки,
 * сортировка, адреса ссылок.
 */
export function useStickyTable(headKey: string): RefObject<HTMLElement> {
    const cardRef = useRef<HTMLElement>(null);
    useEffect(() => (cardRef.current === null ? undefined : stickyTable(cardRef.current, { disclose: false })), [headKey]);

    return cardRef;
}

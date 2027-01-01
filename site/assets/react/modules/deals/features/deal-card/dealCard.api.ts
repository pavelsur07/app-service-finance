import { cardUrl, CHARGE_TYPES } from '../common/dealRoutes.api';
import { apiFetch } from '@/api/client';
import type { Breakdown } from './financial';
import type { DealCard } from './dealCard.types';

export const NEW_CHARGE_TYPE = CHARGE_TYPES + '/new';

export type Body = Record<string, string | number | boolean | Record<string, string> | null>;

/** Изменения сделки; каждое возвращает карточку целиком. */
export function dealApi(dealId: string, csrfToken: string) {
    const send = (method: 'POST' | 'PUT' | 'DELETE', path: string, body?: Body): Promise<DealCard> =>
        apiFetch<DealCard>(`${cardUrl(dealId)}${path}`, { method, body, csrfToken });
    const line = (path: string, id: string): string => `/${path}/${encodeURIComponent(id)}`;

    return {
        preview: (body: Body): Promise<Breakdown> => apiFetch<Breakdown>(cardUrl(dealId) + '/sales/preview', { method: 'POST', body, csrfToken }),
        financial: (path: string, body: Body): Promise<DealCard> => send('POST', path, body),
        confirm: (): Promise<DealCard> => send('POST', '/confirm'),
        cancel: (): Promise<DealCard> => send('POST', '/cancel'),
        addItem: (body: Body): Promise<DealCard> => send('POST', '/items', body),
        saveItem: (id: string, body: Body): Promise<DealCard> => send('PUT', line('items', id), body),
        removeItem: (id: string): Promise<DealCard> => send('DELETE', line('items', id)),
        addCharge: (body: Body): Promise<DealCard> => send('POST', '/charges', body),
        removeCharge: (id: string): Promise<DealCard> => send('DELETE', line('charges', id)),
        addAdjustment: (body: Body): Promise<DealCard> => send('POST', '/adjustments', body),
    };
}

export type DealApi = ReturnType<typeof dealApi>;

export function financialUrl(id: string, day: string): string {
    return cardUrl(id) + '/financials' + (day ? '?asOf=' + encodeURIComponent(day) : '');
}

export function costSourcesUrl(id: string, query: string, page: number): string {
    return cardUrl(id) + '/cost-sources?' + new URLSearchParams({ q: query, page: String(page) });
}

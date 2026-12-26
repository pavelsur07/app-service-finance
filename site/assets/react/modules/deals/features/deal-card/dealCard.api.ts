import { apiFetch } from '@/api/client';
import type { Breakdown } from './financial';
import type { DealCard } from './dealCard.types';

export const DEALS_INDEX = '/deals';
export const CHARGE_TYPES = '/deals/charge-types';
export const NEW_CHARGE_TYPE = '/deals/charge-types/new';

export const cardUrl = (dealId: string): string => `/api/deals/${encodeURIComponent(dealId)}`;

export type Body = Record<string, string | number | Record<string, string> | null>;

/** Изменения сделки; каждое возвращает карточку целиком. */
export function dealApi(dealId: string, csrfToken: string) {
    const send = (method: 'POST' | 'PUT' | 'DELETE', path: string, body?: Body): Promise<DealCard> =>
        apiFetch<DealCard>(`${cardUrl(dealId)}${path}`, { method, body, csrfToken });
    const line = (path: string, id: string): string => `/${path}/${encodeURIComponent(id)}`;

    return {
        preview: (body: Body): Promise<Breakdown> => apiFetch<Breakdown>(cardUrl(dealId) + '/sales/preview', { method: 'POST', body, csrfToken }),
        financial: (path: string, body: Body): Promise<DealCard> => send('POST', path, body),
        saveHeader: (body: Body): Promise<DealCard> => send('PUT', '', body),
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

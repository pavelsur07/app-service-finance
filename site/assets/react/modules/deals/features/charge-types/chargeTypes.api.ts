import { CHARGE_TYPES, DEALS_API } from '../common/dealRoutes.api';
import { apiFetch } from '@/api/client';

export const LIST_URL = DEALS_API + '/charge-types';

/** Страницы, на которые ведут ссылки острова. */
export const ROUTES = {
    new: CHARGE_TYPES + '/new',
    edit: (id: string): string => `${CHARGE_TYPES}/${encodeURIComponent(id)}/edit`,
};

export function setChargeTypeActive(id: string, active: boolean, csrfToken: string, signal: AbortSignal): Promise<void> {
    return apiFetch<void>(`${LIST_URL}/${encodeURIComponent(id)}/active`, {
        method: 'POST',
        body: { active },
        csrfToken,
        signal,
    });
}

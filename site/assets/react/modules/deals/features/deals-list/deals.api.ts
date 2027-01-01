import { DEALS_API } from '../common/dealRoutes.api';
import type { Group } from './deals.types';
import { toSearch, type ListState } from './filters';

export const listUrl = (state: ListState): string => DEALS_API + toSearch(state);

export function registryUrl(filters: string, page: number, group: Group, bucket?: string): string {
    const params = new URLSearchParams(filters);
    params.set('page', String(page));
    if (group) params.set('groupBy', group);
    if (group && bucket) params.set('bucket', bucket);
    return DEALS_API + '/financials?' + params.toString();
}

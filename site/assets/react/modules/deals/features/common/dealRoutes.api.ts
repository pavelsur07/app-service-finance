export const DEALS_INDEX = '/deals';
export const DEALS_API = '/api/deals';
export const NEW_DEAL = `${DEALS_INDEX}/new`;
export const CHARGE_TYPES = `${DEALS_INDEX}/charge-types`;

export const dealHref = (id: string): string => `${DEALS_INDEX}/${encodeURIComponent(id)}`;
export const editHref = (id: string): string => `${dealHref(id)}/edit`;
export const cardUrl = (id: string): string => `${DEALS_API}/${encodeURIComponent(id)}`;
export const saveUrl = (id?: string): string => id === undefined ? DEALS_API : `${cardUrl(id)}/edit`;
export const documentHref = (id: string): string => `/documents/${encodeURIComponent(id)}`;

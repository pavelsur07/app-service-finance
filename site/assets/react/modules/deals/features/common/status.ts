import type { components } from '@/api/schema';

export type DealStatus = components['schemas']['DealCardResponse']['status'];

export const STATUS_CLASS: Record<DealStatus, string> = {
    draft: 'bg-secondary-lt',
    confirmed: 'bg-green-lt',
    cancelled: 'bg-red-lt',
    closed: 'bg-azure-lt',
};

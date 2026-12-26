import type { components } from '@/api/schema';
import type { Option } from '../deals-list/deals.types';

export type DealCard = components['schemas']['DealCardResponse'];
export type DealItem = DealCard['items'][number];
export type DealCharge = DealCard['charges'][number];
export type DealAdjustment = DealCard['adjustments'][number];

/** Пропсы острова из DealController::show. */
export interface DealCardPageProps {
    dealId: string;
    canWrite: boolean;
    canFinanceRead?: boolean;
    canFinanceWrite?: boolean;
    csrfToken: string;
    statuses: Option[];
    types: Option[];
    channels: Option[];
    itemKinds: Option[];
    adjustmentTypes: Option[];
    /** Только включённые типы расходов. */
    chargeTypes: Option[];
}

/** Открытое окно карточки. */
export type Dialog =
    | { kind: 'header' }
    | { kind: 'item'; item: DealItem | null }
    | { kind: 'charge' }
    | { kind: 'adjustment' }
    | { kind: 'confirm' }
    | { kind: 'cancel' }
    | { kind: 'remove-item'; item: DealItem }
    | { kind: 'remove-charge'; charge: DealCharge };

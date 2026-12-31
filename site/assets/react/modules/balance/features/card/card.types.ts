import type { components } from '@/api/schema';

export type Card = components['schemas']['BalanceCardView'];
export type CardAccount = components['schemas']['BalanceCardAccount'];
export type CardMove = components['schemas']['BalanceCardMove'];

/** Карточка счёта или статьи (группа — тоже статья). */
export type CardKind = 'accounts' | 'articles';

export interface CardPageProps {
    kind: CardKind;
    id: string;
}

export type Direction = '' | 'increase' | 'decrease';

/** Отбор движений; имена — как в адресе и API. */
export interface CardFilters {
    search: string;
    direction: Direction;
    /** Счёт статьи; у карточки счёта всегда пусто. */
    account_id: string;
}

export interface CardUrl {
    from: string;
    to: string;
    /** «Счета статьи» вместо движений. */
    view: '' | 'accounts';
    filters: CardFilters;
    page: number;
}

import type { components } from '@/api/schema';

export type Movements = components['schemas']['BalanceMovementsView'];
export type MovementsRow = components['schemas']['BalanceMovementsRow'];
export type Turnover = components['schemas']['BalanceTurnover'];

export interface MovementsPageProps {
    companyId: string;
}

/** Состояние экрана в адресе; пустые даты — период по умолчанию, его выбирает сервер. */
export interface MovementsUrl {
    from: string;
    to: string;
    q: string;
    /** Показаны и счета без движений. */
    all: boolean;
}

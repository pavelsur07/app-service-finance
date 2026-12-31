import type { components } from '@/api/schema';

export type ConnectionCard = components['schemas']['OneCConnectionCardResponse'];
export type Discrepancy = ConnectionCard['discrepancies'][number];
export type Decision = 'keep' | 'apply' | 'cancel' | 'undo';
export type ConnectionState = ConnectionCard['connection'];
export type Organization = ConnectionCard['organizations'][number];
export type BankAccount = ConnectionCard['bank_accounts'][number];
export type MoneyAccount = ConnectionCard['money_accounts'][number];
export type Package = ConnectionCard['packages'][number];
export type IssuedToken = components['schemas']['OneCTokenResponse'];

/** Пропсы острова `onec-connection` из `templates/onec/card.html.twig`. */
export interface ConnectionPageProps {
    connectionId: string;
    name: string;
    canWrite: boolean;
    csrfToken: string;
}

/** Сохранение, которое ещё не видно в карточке: новое значение показывается сразу. */
export type Pending =
    | { kind: 'export'; id: string; allowed: boolean }
    | { kind: 'auto'; id: string }
    | { kind: 'link'; id: string };

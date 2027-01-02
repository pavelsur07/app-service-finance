import type { components } from '@/api/schema';

export type AccountBalances = components['schemas']['AccountBalancesResponse'];
export type CurrencyBalances = AccountBalances['currencies'][number];
export type AccountRow = CurrencyBalances['accounts'][number];
export type AccountGap = NonNullable<AccountRow['gap']>;

export interface Period {
    from: string;
    to: string;
}

/** Пропсы острова `account-balances` из `templates/report/account_balances_structured.html.twig`. */
export interface AccountBalancesPageProps {
    /** CSRF-токен `cash_api` для пересчёта. */
    csrfToken: string;
    canWrite: boolean;
    /** Период без параметров в адресе: с начала месяца по сегодня, даты сервера. */
    defaultPeriod: Period;
}

export type Daily = components['schemas']['AccountDailyBalancesResponse'];

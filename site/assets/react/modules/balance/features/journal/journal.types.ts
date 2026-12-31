import type { components } from '@/api/schema';

export type JournalPage = components['schemas']['BalanceJournalPage'];
export type JournalRow = components['schemas']['BalanceJournalRow'];

export interface Choice {
    id: string;
    label: string;
}

export interface JournalPageProps {
    csrfToken: string;
    /** Сегодня по Москве. */
    today: string;
    currency: string;
    digits: number;
    permissions: { prepare: boolean; post: boolean };
    accounts: Choice[];
    authors: Choice[];
}

/** Фильтры, кроме вкладки статуса; имена — как в адресе и API, пустая строка — фильтр снят. */
export interface JournalFilters {
    search: string;
    from: string;
    to: string;
    kind: string;
    account_id: string;
    source: string;
    author_id: string;
}

export type JournalStatus = '' | 'draft' | 'posted';

/** Состояние экрана в адресе. */
export interface JournalUrl {
    status: JournalStatus;
    filters: JournalFilters;
    page: number;
}

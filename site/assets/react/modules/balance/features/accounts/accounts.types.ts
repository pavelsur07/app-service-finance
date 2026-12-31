import type { components } from '@/api/schema';

export type AccountList = components['schemas']['BalanceAccountList'];
export type AccountRow = components['schemas']['BalanceAccountRow'];
export type ArticleRow = components['schemas']['BalanceArticleRow'];

export interface AccountsPageProps {
    companyId: string;
    csrfToken: string;
    canManage: boolean;
}

export type Tab = 'active' | 'balance' | 'archive';

/** Состояние экрана в адресе. */
export interface AccountsUrl {
    tab: Tab;
    query: string;
    /** Окно нового счёта. */
    create: boolean;
    /** Счёт в окне правки. */
    edit: string | null;
}

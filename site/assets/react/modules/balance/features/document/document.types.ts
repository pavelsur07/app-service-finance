import type { components } from '@/api/schema';

export type Kind = 'opening' | 'operation' | 'correction' | 'reversal';
export type Direction = 'increase' | 'decrease';
export type SaveRequest = components['schemas']['BalanceDocumentSaveRequest'];
export type SavedDocument = components['schemas']['BalanceDocumentSaved'];

/** Счёт, доступный документу. */
export interface DocAccount {
    id: string;
    name: string;
    code: string;
    article: string;
    articlePath?: { id: string; name: string }[];
    side: 'asset' | 'passive';
    /** Остаток сейчас, минимальные единицы. */
    balance: string;
    allowNegative: boolean;
    archived: boolean;
}

export interface DocumentLink {
    id: string;
    number: string;
}

export interface DocumentData {
    id: string;
    number: string;
    version: number;
    status: 'draft' | 'posted';
    kind: Kind;
    date: string;
    reason: string;
    /** Ключ повтора — только у черновика, который пользователь может править. */
    requestKey: string | null;
    /** `amount` — минимальные единицы. */
    lines: { accountId: string; direction: Direction; amount: string }[];
    postedAt: string | null;
    postedBy: string | null;
    original: DocumentLink | null;
    reversal: DocumentLink | null;
    /** Документ создан операцией ДДС. */
    fromCash: boolean;
    /** Операция ДДС для ссылки «Источник ДДС» — только владельцу. */
    cashSource: string | null;
    /** Документ создан документом ОПиУ. */
    fromAccrual: boolean;
    /** Документ ОПиУ для ссылки — только владельцу. */
    accrualSource: string | null;
    /** Корректировка до остатка: счёт и остаток в минимальных единицах. */
    target: { accountId: string; balance: string } | null;
}

export interface DocumentPageProps {
    csrfToken: string;
    today: string;
    book: { currency: string; digits: number; startDate: string; initialized: boolean };
    /** Закрытые месяцы, `ГГГГ-ММ`. */
    closedMonths: string[];
    permissions: { manage: boolean; prepare: boolean; post: boolean };
    accounts: DocAccount[];
    document: DocumentData | null;
}

import { apiFetch } from '@/api/client';
import type { components } from '@/api/schema';
import { LIST_URL as ACCOUNTS_URL } from '../accounts/accounts.api';
import type { DocAccount, SavedDocument, SaveRequest } from './document.types';

export const LIST_URL = '/api/balance/documents';
const documentUrl = (id: string): string => `${LIST_URL}/${encodeURIComponent(id)}`;

/** Страницы раздела. */
export const PAGES = {
    balance: '/balance/',
    journal: '/balance/journal',
    create: '/balance/documents/new',
    newAccount: '/balance/accounts/new',
    document: (id: string): string => `/balance/documents/${encodeURIComponent(id)}`,
    reverse: (id: string): string => `/balance/documents/${encodeURIComponent(id)}?reverse=1`,
    history: (id: string): string => `/balance/history/operation/${encodeURIComponent(id)}`,
    profitDocument: (id: string): string => `/documents/${encodeURIComponent(id)}`,
    cash: (source: string): string => `/balance/cash?source=${encodeURIComponent(source)}`,
    target: (accountId: string, documentId: string): string => `/balance/accounts/${encodeURIComponent(accountId)}/target?document=${encodeURIComponent(documentId)}`,
    account: (id: string): string => `/balance/accounts/${encodeURIComponent(id)}/card`,
};

/** `id: null` — новый документ. Отказ в проведении приходит успешным ответом с `error`. */
export function saveDocument(id: string | null, body: SaveRequest, csrfToken: string): Promise<SavedDocument> {
    return id === null ? apiFetch(LIST_URL, { method: 'POST', body, csrfToken }) : apiFetch(documentUrl(id), { method: 'PUT', body, csrfToken });
}

export function postDocument(id: string, body: components['schemas']['BalanceDocumentPostRequest'], csrfToken: string): Promise<void> {
    return apiFetch<void>(`${documentUrl(id)}/post`, { method: 'POST', body, csrfToken });
}

export function deleteDocument(id: string, version: number, csrfToken: string): Promise<void> {
    return apiFetch<void>(`${documentUrl(id)}?version=${version}`, { method: 'DELETE', csrfToken });
}

export function reverseDocument(id: string, body: components['schemas']['BalanceReversalRequest'], csrfToken: string): Promise<{ id: string }> {
    return apiFetch(`${documentUrl(id)}/reverse`, { method: 'POST', body, csrfToken });
}

/** Счета с остатками на сейчас — после создания счёта в соседней вкладке. */
export async function loadAccounts(): Promise<DocAccount[]> {
    const list = await apiFetch<components['schemas']['BalanceAccountList']>(ACCOUNTS_URL);
    const articles = new Map(list.articles.map((article) => [article.id, article]));

    const path = (id: string): {id: string; name: string}[] => {
        const chain = [];
        for (let item = articles.get(id); item; item = articles.get(item.parentId ?? '')) {
            chain.unshift({id: item.id, name: item.name});
        }
        return chain;
    };

    return list.accounts.map((account) => ({
        id: account.id,
        name: account.name,
        code: account.code,
        articlePath: path(account.articleId),
        article: articles.get(account.articleId)?.name ?? '',
        side: articles.get(account.articleId)?.type === 'passive' ? 'passive' : 'asset',
        balance: account.balance,
        allowNegative: account.allowNegative,
        archived: account.archived,
    }));
}

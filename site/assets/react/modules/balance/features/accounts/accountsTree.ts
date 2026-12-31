import { isSearch, matches } from '@/react/shared/category-tree/tree';
import type { TreeItem, TreeRow } from '@/react/shared/category-tree/tree';
import { sum } from '../common/money';
import type { AccountRow, AccountsUrl, ArticleRow, Tab } from './accounts.types';

/** Строка таблицы: группа статей (`account: null`) или счёт на месте своей конечной статьи. */
export interface AccountNode extends TreeItem {
    article: ArticleRow;
    account: AccountRow | null;
    /** Остаток счёта; у группы — по всем её счетам, отбор на него не влияет. */
    balance: bigint;
}

export const TABS: readonly { id: Tab; label: string }[] = [
    { id: 'active', label: 'Действующие' },
    { id: 'balance', label: 'С остатком' },
    { id: 'archive', label: 'Архив' },
];

const inTab: Record<Tab, (account: AccountRow) => boolean> = {
    active: (account) => !account.archived,
    balance: (account) => !account.archived && BigInt(account.balance) !== 0n,
    archive: (account) => account.archived,
};

export const tabCounts = (accounts: readonly AccountRow[]): Record<Tab, number> => ({
    active: accounts.filter(inTab.active).length,
    balance: accounts.filter(inTab.balance).length,
    archive: accounts.filter(inTab.archive).length,
});

const byId = (articles: readonly ArticleRow[]): Map<string, ArticleRow> => new Map(articles.map((item) => [item.id, item]));

/** Группы над статьёй, от ближайшей к корню. */
function ancestors(articles: ReadonlyMap<string, ArticleRow>, articleId: string): string[] {
    const ids: string[] = [];
    for (let parent = articles.get(articleId)?.parentId ?? null; parent !== null; parent = articles.get(parent)?.parentId ?? null) {
        ids.push(parent);
    }

    return ids;
}

/** Счета вкладки, совпавшие с поиском по названию, коду и статье. */
export function selectAccounts(articles: readonly ArticleRow[], accounts: readonly AccountRow[], tab: Tab, query: string): AccountRow[] {
    const index = byId(articles);
    const hit = (account: AccountRow): boolean => !isSearch(query)
        || matches({ ...account, parentId: null }, query)
        || matches({ id: '', parentId: null, code: null, name: index.get(account.articleId)?.name ?? '' }, query);

    return accounts.filter((account) => inTab[tab](account) && hit(account));
}

function groupByAncestor(articles: readonly ArticleRow[], accounts: readonly AccountRow[]): Map<string, AccountRow[]> {
    const index = byId(articles);
    const groups = new Map<string, AccountRow[]>();
    accounts.forEach((account) => ancestors(index, account.articleId).forEach((id) => groups.set(id, [...(groups.get(id) ?? []), account])));

    return groups;
}

/** Группы, в которых есть отобранные счета, — в порядке «Статей баланса». */
export function groupIds(articles: readonly ArticleRow[], selected: readonly AccountRow[]): string[] {
    const inside = groupByAncestor(articles, selected);

    return articles.filter((item) => inside.has(item.id)).map((item) => item.id);
}

/** При поиске и в архиве дерево раскрыто целиком. */
export const isUnfolded = (tab: Tab, query: string): boolean => isSearch(query) || tab === 'archive';

/** Видимые строки: группы с отобранными счетами и сами счета. */
export function treeRows(
    articles: readonly ArticleRow[],
    accounts: readonly AccountRow[],
    selected: readonly AccountRow[],
    open: ReadonlySet<string>,
    query: string,
    tab: Tab,
): TreeRow<AccountNode>[] {
    const all = groupByAncestor(articles, accounts);
    const inside = groupByAncestor(articles, selected);
    const unfolded = isUnfolded(tab, query);
    const edges = { first: false, last: false };
    const walk = (parentId: string | null, depth: number): TreeRow<AccountNode>[] => articles.filter((item) => item.parentId === parentId).flatMap((article) => {
        if (article.kind === 'article') {
            return selected.filter((account) => account.articleId === article.id).map((account) => ({
                item: { id: account.id, parentId, name: account.name, code: account.code, article, account, balance: BigInt(account.balance) },
                depth,
                childCount: 0,
                open: false,
                hit: isSearch(query),
                ...edges,
            }));
        }
        const childCount = inside.get(article.id)?.length ?? 0;
        if (childCount === 0) {
            return [];
        }
        const isOpen = unfolded || open.has(article.id);
        const balance = sum((all.get(article.id) ?? []).map((account) => BigInt(account.balance)));

        return [
            { item: { id: article.id, parentId, name: article.name, code: null, article, account: null, balance }, depth, childCount, open: isOpen, hit: false, ...edges },
            ...(isOpen ? walk(article.id, depth + 1) : []),
        ];
    });

    return walk(null, 0);
}

export interface Totals {
    asset: bigint;
    passive: bigint;
    /** Актив − пассив. */
    difference: bigint;
}

/** Итоги сторон — по всем счетам, включая архивные. */
export function totals(articles: readonly ArticleRow[], accounts: readonly AccountRow[]): Totals {
    const index = byId(articles);
    const side = (type: ArticleRow['type']): bigint => sum(accounts.filter((account) => index.get(account.articleId)?.type === type).map((account) => BigInt(account.balance)));
    const asset = side('asset');
    const passive = side('passive');

    return { asset, passive, difference: asset - passive };
}

/** Раскрытые ветки вместе с путём до статьи: сохранённый счёт должен быть виден. */
export const revealed = (articles: readonly ArticleRow[], open: readonly string[], articleId: string): string[] => [...new Set([...open, ...ancestors(byId(articles), articleId)])];

export function readUrl(search: string): AccountsUrl {
    const params = new URLSearchParams(search);

    return {
        tab: TABS.find((item) => item.id === params.get('tab'))?.id ?? 'active',
        query: params.get('q') ?? '',
        create: params.get('create') === '1',
        edit: params.get('edit'),
    };
}

export function toSearch({ tab, query, create, edit }: AccountsUrl): string {
    const params = new URLSearchParams();
    if (tab !== 'active') {
        params.set('tab', tab);
    }
    if (query !== '') {
        params.set('q', query);
    }
    if (create) {
        params.set('create', '1');
    }
    if (edit !== null) {
        params.set('edit', edit);
    }
    const text = params.toString();

    return text === '' ? '' : `?${text}`;
}

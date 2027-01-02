import type { ReferenceItem } from '@/react/shared/reference-picker/model';
import { formatShort, withSymbol } from './money';

/** Счёт баланса для выбора. */
export interface PickAccount {
    id: string;
    name: string;
    code: string;
    article: string;
    articlePath?: { id: string; name: string }[];
    side: 'asset' | 'passive';
    /** Остаток сейчас, минимальные единицы. */
    balance?: string;
    archived?: boolean;
}

export function accountItems(
    accounts: readonly PickAccount[],
    taken: ReadonlySet<string>,
    balance?: { digits: number; symbol: string },
): ReferenceItem[] {
    const rows = new Map<string, ReferenceItem>();
    for (const account of accounts) {
        if (account.archived) continue;
        const { id, name, code, side } = account;
        let parentId: string = side;
        rows.set(side, { id: side, name: side === 'asset' ? 'Актив' : 'Пассив', selectable: false });
        for (const article of account.articlePath ?? []) {
            const key = 'article:' + article.id;
            rows.set(key, { id: key, name: article.name, parentId, selectable: false });
            parentId = key;
        }
        rows.set(id, {
            id,
            name,
            code,
            parentId,
            hint: account.articlePath?.length ? code : [account.article, code].join(' · '),
            disabledReason: taken.has(id) ? 'Уже занят' : undefined,
            aside:
                balance && account.balance !== undefined
                    ? withSymbol(formatShort(BigInt(account.balance), balance.digits), balance.symbol)
                    : undefined,
        });
    }
    return [...rows.values()];
}

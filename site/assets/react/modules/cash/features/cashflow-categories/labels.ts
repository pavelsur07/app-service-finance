import { pluralRu } from '@/react/shared/format/plural';
import type { Category } from './cashflowCategories.types';

/** «312 операций, 2 связи»; у группы и системной статьи без операций — пусто. */
export function usageText(item: Category, isGroup: boolean): string {
    const { transactions, links } = item;
    const parts = [
        transactions > 0 ? `${transactions} ${pluralRu(transactions, ['операция', 'операции', 'операций'])}` : '',
        links > 0 ? `${links} ${pluralRu(links, ['связь', 'связи', 'связей'])}` : '',
    ].filter((part) => part !== '');

    return parts.join(', ') || (isGroup || item.system ? '' : 'не используется');
}

/** «42 статьи · 2 отключены». */
export function totalText(items: readonly Category[]): string {
    const disabled = items.filter((item) => item.disabled).length;
    const total = `${items.length} ${pluralRu(items.length, ['статья', 'статьи', 'статей'])}`;

    return disabled > 0 ? `${total} · ${disabled} ${pluralRu(disabled, ['отключена', 'отключены', 'отключено'])}` : total;
}

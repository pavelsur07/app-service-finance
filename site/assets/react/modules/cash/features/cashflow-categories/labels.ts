import { pluralRu } from '@/react/shared/format/plural';
import type { Category } from './cashflowCategories.types';

/** «312 операций, 2 связи»; у группы и системной статьи без операций — пусто. */
export function usageText(item: Category, isGroup: boolean): string {
    const { transactions, deletedTransactions: deleted, links } = item;
    const parts = [
        transactions > 0 ? `${transactions} ${pluralRu(transactions, ['операция', 'операции', 'операций'])}` : '',
        deleted > 0 ? `${deleted} ${pluralRu(deleted, ['удалённая операция', 'удалённые операции', 'удалённых операций'])}` : '',
        links > 0 ? `${links} ${pluralRu(links, ['связь', 'связи', 'связей'])}` : '',
    ].filter((part) => part !== '');

    return parts.join(', ') || (isGroup || item.system ? '' : 'не используется');
}

/** Статья ОПиУ для документа из операции; если документ создавать нельзя, она не подставляется. */
export function plText(item: Category): string {
    if (!item.allowPlDocument) {
        return '—';
    }

    return item.plCategoryName ?? 'статья не выбрана';
}

/** «42 статьи · 2 отключены». */
export function totalText(items: readonly Category[]): string {
    const disabled = items.filter((item) => item.disabled).length;
    const total = `${items.length} ${pluralRu(items.length, ['статья', 'статьи', 'статей'])}`;

    return disabled > 0 ? `${total} · ${disabled} ${pluralRu(disabled, ['отключена', 'отключены', 'отключено'])}` : total;
}

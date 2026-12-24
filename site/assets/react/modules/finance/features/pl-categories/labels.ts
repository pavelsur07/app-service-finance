import { pluralRu } from '@/react/shared/format/plural';
import type { Category } from './plCategories.types';

export const formulaText = (formula: string): string => `= ${formula.replace(/ - /g, ' − ').replace(/ \* /g, ' × ')}`;

/** «312 операций, 1 связь»; итоги и показатели сами в документах не используются. */
export function usageText(item: Category): string {
    if (item.type !== 'LEAF_INPUT') {
        return '';
    }
    const { documentOperations: operations, links } = item;
    const parts = [
        operations > 0 ? `${operations} ${pluralRu(operations, ['операция', 'операции', 'операций'])}` : '',
        links > 0 ? `${links} ${pluralRu(links, ['связь', 'связи', 'связей'])}` : '',
    ].filter((part) => part !== '');

    return parts.join(', ') || 'не используется';
}

/** «27 статей · 5 показателей». */
export function totalText(items: readonly Category[]): string {
    const kpi = items.filter((item) => item.type === 'KPI').length;

    return `${items.length} ${pluralRu(items.length, ['статья', 'статьи', 'статей'])} · ${kpi} ${pluralRu(kpi, ['показатель', 'показателя', 'показателей'])}`;
}

/** «неизвестный код X» / «неизвестные коды X, Y». */
export const unknownCodesText = (codes: readonly string[]): string => `${codes.length > 1 ? 'неизвестные коды' : 'неизвестный код'} ${codes.join(', ')}`;

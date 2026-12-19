import type { Assignment, Target, TransactionRow, Value } from './transactions.types';

export function chunks<T>(items: readonly T[]): T[][] {
    const parts: T[][] = [];
    for (let i = 0; i < items.length; i += 100) {
        parts.push(items.slice(i, i + 100));
    }

    return parts;
}

export function eligible<T extends Pick<Target, 'split' | 'unallocated'>>(items: readonly T[], field: Assignment['field'] | 'delete' = 'category'): T[] {
    return items.filter((item) => !item.split && (field !== 'category' || item.unallocated));
}

export function successText(field: Assignment['field'], label: string, count: number): string {
    if (count === 0) return 'Значения не изменились.';
    if (count > 1) return `«${label}» — назначено операций: ${count}.`;
    if (field === 'category') return `Статья «${label}» назначена.`;

    return `${field === 'project' ? 'Проект' : 'Контрагент'} «${label}» назначен.`;
}

export function target(row: TransactionRow): Target {
    return {
        id: row.id, category_id: row.category_id, split: row.splits_count > 1, unallocated: row.unallocated,
        counterparty_id: row.counterparty?.id ?? null, project_id: row.project?.id ?? null, center_id: row.center_id,
    };
}

export function expected(item: Target, field: Assignment['field']): Value {
    if (field === 'category') return item.category_id;
    if (field === 'counterparty') return item.counterparty_id;

    return item.project_id && item.center_id ? { project_id: item.project_id, center_id: item.center_id } : null;
}

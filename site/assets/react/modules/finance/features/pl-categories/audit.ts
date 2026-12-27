export interface Issue {
    kind: string;
    ids: string[];
    severity: 'info' | 'review' | 'error';
    source: 'system' | 'rule' | 'ai';
    message: string;
    url?: string;
}

export interface Audit {
    paths: Record<string, string>;
    inputs: Record<string, string[]>;
    issues: Issue[];
    warning?: string;
    period?: string;
    effect?: Record<string, number>;
    conditional?: string[];
    operations?: number;
    links?: { href: string; label: string }[];
}

export interface Suggestions {
    state: 'disabled' | 'insufficient' | 'pending' | 'failed' | 'budget' | 'ready' | 'stale';
    checked: number;
    total: number;
    issues?: Issue[];
}

export const filters = {
    unused: 'Без операций', zero: 'Операции без итога', detail: 'Возможная детализация',
    all: 'Все замечания', duplicates: 'Возможные дубли', error: 'Ошибки', review: 'Требуют проверки',
    info: 'Справочно', ai: 'ИИ', rule: 'Правила', system: 'Система',
};
export type Filter = keyof typeof filters;

export function filterIssues(issues: Issue[], filter: Filter, hidden: Issue[]): Issue[] {
    return issues.filter((item) => !hidden.includes(item) && (
        filter === 'all' || filter === item.source || filter === item.severity
        || (['unused', 'zero', 'detail'].includes(filter) && filter === item.kind)
        || (filter === 'duplicates' && ['ai', 'duplicate'].includes(item.kind))
    ));
}

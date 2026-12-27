import { expect, it } from 'vitest';
import { filterIssues, type Issue } from './audit';

it('отделяет дубли от ошибок и скрывает замечания только текущего просмотра', () => {
    const base: Issue = { kind: 'duplicate', ids: ['a','b'], source: 'rule', severity: 'review', message: 'Названия' };
    const ai: Issue = { ...base, kind: 'ai', source: 'ai' };
    const error: Issue = { ...base, kind: 'cycle', severity: 'error', source: 'system' };
    expect(filterIssues([base, ai, error], 'duplicates', [])).toEqual([base, ai]);
    expect(filterIssues([base, ai, error], 'all', [base])).toEqual([ai, error]);
    expect(filterIssues([base, ai, error], 'error', [])).toEqual([error]);
});

it('отличает нулевой итог от отсутствия операций', () => {
    const unused: Issue = { kind: 'unused', ids: ['a'], source: 'system', severity: 'info', message: 'Нет операций' };
    const zero = { ...unused, kind: 'zero' };
    const detail = { ...unused, kind: 'detail' };
    for (const kind of ['unused', 'zero', 'detail'] as const) {
        expect(filterIssues([unused, zero, detail], kind, []).map((issue) => issue.kind)).toEqual([kind]);
    }
});

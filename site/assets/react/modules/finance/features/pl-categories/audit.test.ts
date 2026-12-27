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

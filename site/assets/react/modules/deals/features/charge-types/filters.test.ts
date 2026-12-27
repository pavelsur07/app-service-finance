import { expect, it } from 'vitest';
import { readState, toSearch, apiSearch } from './filters';
it('по умолчанию активные, явный пустой isActive показывает все', () => {
    expect(readState('').isActive).toBe('1');
    expect(readState('?isActive=').isActive).toBe('');
    expect(readState('?page=abc').page).toBe(1);
});
it('сохраняет вкладку, поиск, вид и страницу', () => {
    const state = { isActive: '', q: 'Тип', kind: 'service', page: 2 };
    expect(readState(toSearch(state))).toEqual(state);
});
it('явно запрашивает активные в API', () => {
    expect(apiSearch(readState(''))).toBe('?isActive=1');
});

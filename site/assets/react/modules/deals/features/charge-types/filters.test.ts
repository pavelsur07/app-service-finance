import { describe, expect, it } from 'vitest';
import { activityLabel, readState, toSearch } from './filters';

describe('адрес «Типов расходов»', () => {
    it('читает фильтр и страницу, мусор в странице — первая', () => {
        expect(readState('?isActive=0&page=3')).toEqual({ isActive: '0', page: 3 });
        expect(readState('')).toEqual({ isActive: '', page: 1 });
        expect(readState('?isActive=&page=-2')).toEqual({ isActive: '', page: 1 });
        expect(readState('?page=abc')).toEqual({ isActive: '', page: 1 });
    });

    it('не пишет пустой фильтр и первую страницу', () => {
        expect(toSearch({ isActive: '', page: 1 })).toBe('');
        expect(toSearch({ isActive: '1', page: 1 })).toBe('?isActive=1');
        expect(toSearch({ isActive: '0', page: 2 })).toBe('?isActive=0&page=2');
    });

    it('неизвестное значение фильтра доходит до API как есть', () => {
        expect(toSearch(readState('?isActive=maybe'))).toBe('?isActive=maybe');
        expect(activityLabel('maybe')).toBe('maybe');
        expect(activityLabel('1')).toBe('Активные');
    });
});

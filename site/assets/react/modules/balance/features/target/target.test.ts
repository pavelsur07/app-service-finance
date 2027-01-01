import { expect, it } from 'vitest';
import { distribute, direction, signed } from './target';

it('меняет свою сторону обратно, другую так же', () => {
    expect(direction(5n,true)).toBe('decrease');
    expect(direction(-5n,true)).toBe('increase');
    expect(direction(5n,false)).toBe('increase');
    expect(direction(-5n,false)).toBe('decrease');
});
it('последнему счёту достаётся остаток, переполнение запрещено', () => {
    expect(distribute(-100n,['30','20',''],0)).toEqual([30n,20n,50n]);
    expect(distribute(100n,['101',''],0)).toBeNull();
    expect(distribute(100n,[''],0)).toEqual([100n]);
    expect(signed('-13',0)).toBe(-13n);
    expect(signed('1.01',0)).toBeNull();
    expect(signed('0',2)).toBe(0n);
});

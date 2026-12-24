import { expect, it } from 'vitest';
import { columnWidth, readBranches, readDensity, scrollStep } from './preferences';

it('ограничивает ширину статьи и оставляет место для суммы', () => {
    expect(columnWidth(20, 1200)).toBe(140);
    expect(columnWidth(900, 1200)).toBe(520);
    expect(columnWidth(300, 360)).toBe(200);
});

it('по умолчанию уплотняет таблицу только на узком экране', () => {
    expect(readDensity(null, true)).toBe(true);
    expect(readDensity('normal', true)).toBe(false);
    expect(readDensity('compact', false)).toBe(true);
    expect(readDensity('invalid', false)).toBe(false);
});

it('восстанавливает только существующие ветки и игнорирует повреждённое состояние', () => {
    expect([...readBranches('["a","b",2]', ['a', 'c'])]).toEqual(['a']);
    expect(readBranches('{', ['a']).size).toBe(0);
    expect(readBranches('null', ['a']).size).toBe(0);
});

it('листит на ширину видимых данных между статьями и закреплённым итогом', () => {
    expect(scrollStep(1100, 280, 180)).toBe(640);
    expect(scrollStep(360, 160, 0)).toBe(200);
    expect(scrollStep(300, 240, 0)).toBe(60);
});

import { describe, expect, it } from 'vitest';
import { formatMinor, sum, toDecimal } from './money';

describe('деньги в минимальных единицах', () => {
    it('переводит в десятичную строку по точности валюты', () => {
        expect([toDecimal(5n, 2), toDecimal(-12345n, 2), toDecimal(700n, 0), toDecimal(-1n, 3)]).toEqual(['0.05', '-123.45', '700', '-0.001']);
    });

    it('не теряет точность больше 2^53', () => {
        expect(sum([9007199254740993n, 9223372036854775807n])).toBe(9232379236109516800n);
        expect(formatMinor(-9007199254740993n, 2)).toBe('−90\u00a0071\u00a0992\u00a0547\u00a0409,93');
    });
});

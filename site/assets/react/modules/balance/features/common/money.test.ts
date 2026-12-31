import { describe, expect, it } from 'vitest';
import { formatMinor, formatShort, formatSigned, parseMinor, sum, toDecimal } from './money';

describe('деньги в минимальных единицах', () => {
    it('переводит в десятичную строку по точности валюты', () => {
        expect([toDecimal(5n, 2), toDecimal(-12345n, 2), toDecimal(700n, 0), toDecimal(-1n, 3)]).toEqual(['0.05', '-123.45', '700', '-0.001']);
    });

    it('не теряет точность больше 2^53', () => {
        expect(sum([9007199254740993n, 9223372036854775807n])).toBe(9232379236109516800n);
        expect(formatMinor(-9007199254740993n, 2)).toBe('−90\u00a0071\u00a0992\u00a0547\u00a0409,93');
    });

    it('разбирает ввод с пробелами, запятой и точкой', () => {
        expect(['1 500', '1\u00a0500,5', '1500.05', ' 0,01 '].map((text) => parseMinor(text, 2))).toEqual([150000n, 150050n, 150005n, 1n]);
        expect(parseMinor('90071992547409,93', 2)).toBe(9007199254740993n);
        expect(parseMinor('1500', 0)).toBe(1500n);
    });

    it('отклоняет ноль, минус, лишние знаки и переполнение', () => {
        expect(['', '0', '0,00', '-5', '1,234', '1e3', 'abc', '1,', '92233720368547758,08'].map((text) => parseMinor(text, 2))).toEqual(Array(9).fill(null));
        expect(parseMinor('1,5', 0)).toBeNull();
        expect(parseMinor('92233720368547758,07', 2)).toBe(9223372036854775807n);
    });

    it('показывает копейки, только когда они есть', () => {
        expect([formatShort(150000n, 2), formatShort(150050n, 2), formatShort(-5n, 2), formatSigned(150000n, 2), formatSigned(0n, 2), formatSigned(-100n, 0)]).toEqual(['1\u00a0500', '1\u00a0500,50', '−0,05', '+1\u00a0500', '0', '−100']);
    });
});

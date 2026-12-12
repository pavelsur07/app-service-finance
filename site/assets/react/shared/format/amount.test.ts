import { describe, expect, it } from 'vitest';
import { formatDecimal, splitAmount } from './amount';

const NBSP = ' ';
const MINUS = '−';

describe('formatDecimal — как Twig vf_number', () => {
    it('группирует тысячи неразрывным пробелом и ставит запятую', () => {
        expect(formatDecimal('1234567.5', 2)).toBe(`1${NBSP}234${NBSP}567,50`);
    });
    it('округляет половину от нуля без float', () => {
        expect(formatDecimal('0.005', 2)).toBe('0,01');
        expect(formatDecimal('-2.345', 2)).toBe(`${MINUS}2,35`);
        expect(formatDecimal('99999999999999.995', 2)).toBe(`100${NBSP}000${NBSP}000${NBSP}000${NBSP}000,00`);
    });
    it('без знаков после запятой', () => {
        expect(formatDecimal('1500.5', 0)).toBe(`1${NBSP}501`);
    });
    it('ноль не бывает отрицательным', () => {
        expect(formatDecimal('-0.001', 2)).toBe('0,00');
    });
});

describe('splitAmount — как Twig vf_amount', () => {
    it('приход: плюс, копейки отдельно', () => {
        expect(splitAmount('85000', { signed: true })).toEqual({ whole: `+85${NBSP}000`, minor: ',00', zero: false });
    });
    it('расход хранится без знака: negate даёт минус', () => {
        expect(splitAmount('1500.5', { signed: true, negate: true })).toEqual({ whole: `${MINUS}1${NBSP}500`, minor: ',50', zero: false });
    });
    it('ноль без знака и приглушён', () => {
        expect(splitAmount('0.00', { signed: true, negate: true })).toEqual({ whole: '0', minor: ',00', zero: true });
    });
    it('мусор — ошибка, а не NaN на экране', () => {
        expect(() => splitAmount('1e5')).toThrow();
    });
});

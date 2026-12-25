import { describe, expect, it } from 'vitest';
import { add, byProject } from './summary';

describe('Ведомость', () => {
    it('складывает копейки без потери точности', () => {
        expect(add('1000000000000.99', '0.02')).toBe('1000000000001.01');
        expect(add('', '0.1')).toBe('0.10');
    });
    it('сворачивает операции разных статей в проект', () => {
        expect(byProject([
            {project:'a',kind:'fixed',amount:'10.00'},
            {project:'a',kind:'fixed',amount:'2.25'},
            {project:'a',kind:'bonus',amount:'3.00'},
        ])).toEqual({a:{fixed:'12.25',bonus:'3.00'}});
    });
});

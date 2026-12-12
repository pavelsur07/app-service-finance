import { describe, expect, it } from 'vitest';
import { pluralRu } from './plural';

const forms: [string, string, string] = ['операция', 'операции', 'операций'];

describe('pluralRu', () => {
    it.each([
        [1, 'операция'], [21, 'операция'], [101, 'операция'],
        [2, 'операции'], [4, 'операции'], [22, 'операции'],
        [0, 'операций'], [5, 'операций'], [11, 'операций'], [12, 'операций'], [14, 'операций'], [111, 'операций'], [25, 'операций'],
    ])('%i → %s', (n, expected) => {
        expect(pluralRu(n, forms)).toBe(expected);
    });
});

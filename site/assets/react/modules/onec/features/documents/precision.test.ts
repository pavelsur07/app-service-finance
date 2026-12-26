import { describe, expect, it } from 'vitest';
import { precision } from './precision';

describe('precision', () => {
    it.each([
        ['40', 0, 0],
        ['40.000', 0, 0],
        ['1.250', 0, 2],
        ['100.5', 2, 2],
        ['0.12345', 2, 5],
        ['-7.10', 2, 2],
        ['100', 2, 2],
    ])('%s, не меньше %i → %i', (value, min, expected) => {
        expect(precision(value, min)).toBe(expected);
    });
});

import { describe, expect, it } from 'vitest';
import { busyHoldMs } from './useDelayedBusy';

describe('busyHoldMs', () => {
    it('не показанный индикатор снимается сразу', () => {
        expect(busyHoldMs(null, 1_000)).toBe(0);
    });

    it('показанный недавно держится до минимума', () => {
        expect(busyHoldMs(1_000, 1_100, 300)).toBe(200);
    });

    it('показанный давно снимается сразу', () => {
        expect(busyHoldMs(1_000, 2_000, 300)).toBe(0);
    });
});

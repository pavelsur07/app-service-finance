import { describe, expect, it } from 'vitest';
import { placePopover } from './placement.js';

const viewport = { width: 1440, height: 700 };
const anchor = (top: number, left: number, width = 300, height = 36) => ({ top, bottom: top + height, left, right: left + width });

describe('placePopover', () => {
    it('opens below when the popover fits', () => {
        const p = placePopover({ anchor: anchor(100, 100), height: 400, width: 440, viewport });
        expect(p).toEqual({ up: false, top: 140, bottom: null, left: 100, width: 440, maxHeight: 400 });
    });

    it('opens up near the bottom of the screen and caps height by the space above', () => {
        const p = placePopover({ anchor: anchor(600, 100), height: 800, width: 440, viewport });
        expect(p.up).toBe(true);
        expect(p.top).toBeNull();
        expect(p.bottom).toBe(700 - 600 + 4);
        expect(p.maxHeight).toBe(600 - 4 - 8);
    });

    it('stays below when there is less room above, capping height by the room below', () => {
        const p = placePopover({ anchor: anchor(200, 100), height: 800, width: 440, viewport });
        expect(p.up).toBe(false);
        expect(p.maxHeight).toBe(700 - 236 - 4 - 8);
    });

    it('is never narrower than the field', () => {
        expect(placePopover({ anchor: anchor(100, 100, 600), height: 100, width: 440, viewport }).width).toBe(600);
    });

    it('aligns to the right edge of the field when it would overflow the screen', () => {
        const p = placePopover({ anchor: anchor(100, 1200, 200), height: 100, width: 440, viewport });
        expect(p.left).toBe(1400 - 440);
    });

    it('fits a narrow screen with margins', () => {
        const p = placePopover({ anchor: anchor(100, 20, 350), height: 100, width: 440, viewport: { width: 390, height: 800 } });
        expect(p).toMatchObject({ left: 8, width: 390 - 16 });
    });
    it('keeps the given side while the list shrinks (typing in search)', () => {
        const p = placePopover({ anchor: anchor(400, 100), height: 120, width: 440, viewport, side: 'up' });
        expect(p).toMatchObject({ up: true, top: null, bottom: 304, maxHeight: 120 });
    });
});

it('перекрывает поле при нехватке пяти строк с поиском и закреплёнными кнопками', () => {
    expect(placePopover({ anchor: anchor(180, 90, 500), height: 440, width: 400, fixedWidth: true, minHeight: 280, viewport: { ...viewport, height: 400 } }))
        .toMatchObject({ top: 8, maxHeight: 384, width: 400 });
});

it('оставляет обычному меню место для результата запроса над кнопкой', () => {
    const p = placePopover({ anchor: anchor(640, 200), height: 60, width: 300, viewport, grow: true });
    expect(p).toMatchObject({ up: true, bottom: 64, maxHeight: 628 });
});

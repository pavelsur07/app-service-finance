import { describe, expect, it } from 'vitest';
import { menuLeft } from './menuLeft';

// Экран 1440 px, сайдбар 240 px, окно периода 360 px.
const area = { left: 240, right: 1440 };
const width = 360;

describe('menuLeft', () => {
    it('далеко от сайдбара — по правому краю кнопки', () => {
        expect(menuLeft({ anchor: { left: 900, right: 1060 }, width, area })).toBe(700);
    });

    it('у сайдбара — по левому краю кнопки, а не под сайдбар', () => {
        expect(menuLeft({ anchor: { left: 281, right: 441 }, width, area })).toBe(281);
    });

    it('на границе, где меню ещё помещается слева от правого края кнопки', () => {
        expect(menuLeft({ anchor: { left: 448, right: 608 }, width, area })).toBe(248);
        expect(menuLeft({ anchor: { left: 447, right: 607 }, width, area })).toBe(447);
    });

    it('узкий экран с сайдбаром: по левому краю не помещается — сдвигается от правого края экрана', () => {
        expect(menuLeft({ anchor: { left: 400, right: 560 }, width, area: { left: 240, right: 700 } })).toBe(332);
    });

    it('телефон: сайдбара нет, меню остаётся на экране с отступом', () => {
        const phone = { left: 0, right: 390 };
        expect(menuLeft({ anchor: { left: 32, right: 192 }, width, area: phone })).toBe(22);
        expect(menuLeft({ anchor: { left: 32, right: 192 }, width: 374, area: phone })).toBe(8);
    });
});

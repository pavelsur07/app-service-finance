/** Отступ меню от краёв рабочей области, px. */
export const MARGIN = 8;

export interface MenuLeftInput {
    /** Края кнопки. */
    anchor: { left: number; right: number };
    /** Ширина меню. */
    width: number;
    /** Рабочая область: слева — край содержимого страницы (правее сайдбара), справа — край экрана. */
    area: { left: number; right: number };
}

/**
 * Левый край меню: по правому краю кнопки; если так оно зашло бы под сайдбар — по левому краю
 * кнопки. В обоих случаях не выходит за рабочую область.
 */
export function menuLeft({ anchor, width, area }: MenuLeftInput): number {
    const min = area.left + MARGIN;
    const byRight = anchor.right - width;

    return Math.max(min, Math.min(byRight >= min ? byRight : anchor.left, area.right - MARGIN - width));
}

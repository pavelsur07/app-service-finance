/** Отступ окна от поля и от края экрана, px. */
const GAP = 4;
const MARGIN = 8;

/**
 * Положение выпадающего окна от поля: вниз, если помещается, иначе туда, где места больше;
 * высота ограничена этим местом, ширина — экраном; у правого края — по правому краю поля.
 * Ровно одно из top/bottom не null — координаты для position: fixed.
 *
 * @param {{anchor: {top: number, bottom: number, left: number, right: number}, height: number, width: number, viewport: {width: number, height: number}, grow?:boolean, fixedWidth?:boolean, minHeight?:number, side?: 'up'|'down'}} input
 *   anchor — прямоугольник поля; height — естественная высота окна; width — желаемая ширина (не уже поля);
 *   side — сторона, выбранная при открытии: при перерисовке (ввод в поиск) окно не перескакивает
 * @returns {{up: boolean, top: number|null, bottom: number|null, left: number, width: number, maxHeight: number}}
 */
export function placePopover({ anchor, height, width, viewport, side, grow = false, fixedWidth = false, minHeight = 0 }) {
  const w = Math.min(fixedWidth ? width : Math.max(width, anchor.right - anchor.left), viewport.width - 2 * MARGIN);
  let left = anchor.left;
  if (left + w > viewport.width - MARGIN) left = anchor.right - w;
  left = Math.max(MARGIN, Math.min(left, viewport.width - MARGIN - w));

  const below = viewport.height - anchor.bottom - GAP - MARGIN;
  const above = anchor.top - GAP - MARGIN;
  const up = side ? side === 'up' : height > below && above > below;

  if (height > Math.max(above, below) && Math.max(above, below) < minHeight) {
    return { up, top: MARGIN, bottom: null, left, width: w, maxHeight: viewport.height - 2 * MARGIN };
  }

  return {
    up,
    top: up ? null : anchor.bottom + GAP,
    bottom: up ? viewport.height - anchor.top + GAP : null,
    left,
    width: w,
    maxHeight: Math.max(0, Math.min(grow ? viewport.height : height, up ? above : below)),
  };
}

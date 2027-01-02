export interface Placement { up: boolean; top: number | null; bottom: number | null; left: number; width: number; maxHeight: number }
export function placePopover(input: {
    anchor: { top: number; bottom: number; left: number; right: number };
    height: number;
    width: number;
    viewport: { width: number; height: number };
    grow?: boolean;
    fixedWidth?: boolean;
    minHeight?: number;
    side?: 'up' | 'down';
}): Placement;

import type { Plan } from './calendar';
import type { Command } from './changes';
export interface Warning {
    date: string;
    amount: string;
}
export interface MovePreview {
    day: string;
    balances: { name: string; currency: string; before: string; after: string; warning: Warning | null }[];
    excluded: string[];
}
export interface MoveActions {
    csrfToken: string;
    save: (command: Command, notice?: string) => Promise<void>;
}
export interface Drag {
    plan: Plan;
    date: string | null;
    x: number;
    y: number;
    released: boolean;
    strip?: string[];
}
export interface GridActions extends MoveActions {
    canMove: boolean;
    separate: boolean;
    setSeparate: (value: boolean) => void;
}

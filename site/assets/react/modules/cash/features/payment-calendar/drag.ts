import { dateOf, monday, shift } from './calendar';
import type { Plan } from './calendar';
import type { Warning } from './drag.types';
export function canDrag(plan: Pick<Plan, 'status' | 'frozen' | 'matched'>, write: boolean): boolean {
    return write && !plan.frozen && !plan.matched && plan.status !== 'PAID';
}
function days(from: string, to: string): number {
    return (dateOf(to).getTime() - dateOf(from).getTime()) / 86400000;
}
export function dropDate(original: string, column: string, week: boolean, today: string): string | null {
    const date = week ? shift(column, days(monday(original), original)) : column;
    return date >= today && date !== original ? date : null;
}
export function offsetLabel(from: string, to: string): string {
    const n = days(from, to);
    const suffix = new Intl.PluralRules('ru').select(Math.abs(n));
    return (n < 0 ? '−' : '+') + Math.abs(n) + ' ' + (suffix === 'one' ? 'день' : suffix === 'few' ? 'дня' : 'дней');
}
export function needsConfirmation(warnings: (Warning | null)[], excluded: string[]): boolean {
    return warnings.some(Boolean) || excluded.length > 0;
}

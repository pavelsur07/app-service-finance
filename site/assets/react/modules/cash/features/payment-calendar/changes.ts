import { apiFetch } from '@/api/client';
import type { Gap, Plan } from './calendar';
export function creationKey(): string {
    const time = Date.now().toString(16).padStart(12, '0');
    const uuid = crypto.randomUUID();
    return time.slice(0, 8) + '-' + time.slice(8) + '-7' + uuid.slice(15);
}
export interface Command {
    action: 'move' | 'edit' | 'create' | 'pay' | 'return' | 'cancel' | 'undo';
    ids?: string[];
    versions?: Record<string, number>;
    date?: string;
    token?: string;
    [key: string]: unknown;
}
export function batch(action: Command['action'], plans: Plan[], date?: string): Command {
    return {
        action,
        date,
        ids: plans.map((p) => p.id),
        versions: Object.fromEntries(plans.map((p) => [p.id, p.version])),
    };
}
export function paymentNotice(action: Command['action']): string {
    return {
        move: 'Дата изменена.',
        edit: 'Изменения сохранены.',
        create: 'Операция добавлена.',
        pay: 'Отмечено оплаченным. Остаток изменится, когда появится операция по счёту.',
        return: 'Возвращено в план.',
        cancel: 'Операция отменена.',
        undo: 'Действие отменено.',
    }[action];
}
interface PreviewWarnings {
    wasGap: boolean;
    partial: boolean;
    currencyGap: boolean;
    accountGap: boolean;
}
export function previewMessage({ wasGap, partial, currencyGap, accountGap }: PreviewWarnings): string {
    if (partial) return 'Оценка неполная';
    if (currencyGap) return 'Есть валютный разрыв';
    if (accountGap) return 'Не хватит денег на отдельном счёте';
    return wasGap ? 'Разрыв закроется' : 'Разрыва нет';
}
interface Minimum {
    accountGaps: Record<string, Gap>;

    excluded: string[];
    currencyGaps: Record<string, Gap | null>;
    amount: string;
    date: string;
    gap: Gap | null;
}
export interface Effect {
    before: Minimum;
    after: Minimum;
    best: string | null;
}
export const preview = (body: Command, csrfToken: string, signal: AbortSignal): Promise<Effect> =>
    apiFetch('/api/cash/payment-calendar/preview', { method: 'POST', csrfToken, body, signal });
export const change = (body: Command, csrfToken: string): Promise<{ undo: string | null }> =>
    apiFetch('/api/cash/payment-calendar/change', { method: 'POST', csrfToken, body });

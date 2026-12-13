import type { components } from '@/api/schema';
type Schema = components['schemas'];
export type Scope = Schema['PartnerScope'];
export type Cabinet = Schema['PartnerOverview'];
export type EventRow = Schema['PartnerEvent'];
export type Invite = Extract<Schema['PartnerResult'], { email: string }>;
export type Matrix = Cabinet['assignments'];
export type Operation = Schema['PartnerCommand']['operation'];
export type Result = Schema['PartnerResult'];
export type Command = (operation: Operation, body?: Record<string, unknown>) => Promise<Result>;
export const levels: Record<string, string> = { none: 'Нет доступа', read: 'Чтение', write: 'Чтение и ввод' };
export function groupClients(rows: Scope[]) {
    const groups = new Map<string, Scope[]>();
    for (const row of rows) groups.set(row.client_id, [...(groups.get(row.client_id) ?? []), row]);
    return groups;
}
export function visibleIds(ids: string[], rows: Scope[]) {
    const visible = new Set(rows.filter((r) => r.assigned && !r.expired && !r.suspended).map((r) => r.id));
    return ids.filter((id) => visible.has(id));
}
export function changes(rows: Scope[], draft: Matrix) {
    return rows
        .filter((r) => r.manageable)
        .flatMap((r) =>
            Object.entries(draft[r.id] ?? {}).map(([employee, permission]) => ({
                scope: r.id,
                employee,
                permission,
                version: r.version,
                consent: r.consent_id,
            })),
        );
}

import type { Cabinet } from './model';
export function initialPermissions(
    companies: Cabinet['companies'],
    scopes: Cabinet['scopes'],
): Record<string, string> {
    return Object.fromEntries(
        Object.keys(companies).map((id) => [id, scopes.find((s) => s.company_id === id)?.permission ?? 'none']),
    );
}
export function invitationToken(value: string): string {
    const code = value.trim().split('#invite=').pop() ?? '';
    return /^[a-f0-9]{64}$/.test(code) ? code : '';
}

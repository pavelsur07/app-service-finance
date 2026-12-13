import { describe, it, expect } from 'vitest';
import { initialPermissions, invitationToken } from './owner';
describe('Согласие собственника', () => {
    it('не открывает новую компанию автоматически', () =>
        expect(
            initialPermissions({ a: 'А', b: 'Б' }, [
                { id: '1', company_id: 'a', permission: 'read', name: 'А', employees: null },
            ]),
        ).toEqual({ a: 'read', b: 'none' }));
    it('не переносит старые права в новое приглашение', () =>
        expect(initialPermissions({ a: 'А' }, [])).toEqual({ a: 'none' }));
    it('извлекает только полный код из ссылки', () => {
        const token = 'a'.repeat(64);
        expect(invitationToken('https://example.test/partners#invite=' + token)).toBe(token);
        expect(invitationToken('short')).toBe('');
    });
});
